"use strict";
// TLS admission/reverse proxy only. CitrineOS remains the OCPP protocol server.
const https = require("node:https"),
  http = require("node:http");
const { readFileSync } = require("node:fs");
const { createHmac, createHash, randomUUID } = require("node:crypto");
const MAX_CONNECTIONS = 512;
const FRONTEND_TIMEOUT_MS = 10000;
function createIngress(config) {
  const auth = new URL(config.authUrl),
    upstream = new URL(config.upstreamUrl);
  const admissionLimit = config.admissionLimit ?? 32;
  if (
    !Number.isInteger(admissionLimit) ||
    admissionLimit < 1 ||
    admissionLimit > MAX_CONNECTIONS
  ) {
    throw Error("Invalid ingress admission limit");
  }
  const loopback = (u) =>
    ["127.0.0.1", "localhost", "[::1]"].includes(u.hostname);
  if (
    typeof config.secret !== "string" ||
    config.secret.length < 32 ||
    auth.username ||
    auth.password ||
    upstream.username ||
    upstream.password ||
    auth.search ||
    upstream.search ||
    upstream.pathname !== "/"
  )
    throw Error("Invalid ingress configuration");
  if (
    auth.protocol !== "https:" &&
    !(config.localTest && loopback(auth) && auth.protocol === "http:")
  )
    throw Error("Authentication requires HTTPS");
  if (
    upstream.protocol !== "https:" &&
    !(loopback(upstream) && upstream.protocol === "http:")
  )
    throw Error("Upstream requires TLS or loopback");
  const server = https.createServer(
    {
      key: config.key,
      cert: config.cert,
      ca: config.clientCa,
      minVersion: "TLSv1.2",
      requestCert: !!config.clientCa,
      rejectUnauthorized: !!config.clientCa,
      handshakeTimeout: FRONTEND_TIMEOUT_MS,
      headersTimeout: FRONTEND_TIMEOUT_MS,
      requestTimeout: 15000,
      connectionsCheckingInterval: 1000,
    },
    (_, res) => {
      res.writeHead(404);
      res.end();
    },
  );
  server.maxConnections = MAX_CONNECTIONS;
  const activeIdentities = new Map();
  let pendingAdmissions = 0;
  const sockets = new Set();
  const tunnels = new Set();
  let shuttingDown = false;
  let shutdownPromise;
  server.on("connection", (socket) => {
    if (shuttingDown) return socket.destroy();
    sockets.add(socket);
    socket.once("close", () => sockets.delete(socket));
  });
  // A process stop is transport teardown, not a charging-session stop.
  // Node's server.close() alone does not close upgraded WebSockets.
  server.shutdown = () => {
    if (shutdownPromise) return shutdownPromise;
    shuttingDown = true;
    shutdownPromise = new Promise((resolve, reject) => {
      server.close((error) => {
        if (error && error.code !== "ERR_SERVER_NOT_RUNNING") reject(error);
        else resolve();
      });
      for (const close of tunnels) close();
      for (const socket of sockets) socket.destroy();
    });
    return shutdownPromise;
  };
  server.on("upgrade", async (request, socket, head) => {
    let proxy,
      remote,
      timer,
      upstreamDeadline,
      identityLease,
      admissionPending = false,
      authPending = false;
    if (shuttingDown) return socket.destroy();
    const disconnected = new AbortController();
    const finishAdmission = () => {
      if (!admissionPending) return;
      admissionPending = false;
      pendingAdmissions--;
    };
    const release = () => {
      disconnected.abort();
      finishAdmission();
      tunnels.delete(close);
      clearInterval(timer);
      clearTimeout(upstreamDeadline);
      proxy?.destroy();
      remote?.destroy();
      if (identityLease && activeIdentities.get(identity) === identityLease) {
        activeIdentities.delete(identity);
      }
    };
    const close = () => {
      release();
      socket.destroy();
    };
    tunnels.add(close);
    socket.on("error", close);
    socket.on("close", release);
    const deny = (code = 401) => {
      // Rejected handshakes must release their source lease even if the peer
      // keeps its read side open. Flush the HTTP rejection, then close TLS.
      release();
      if (!socket.destroyed)
        socket.end(
          `HTTP/1.1 ${code} Rejected\r\nConnection: close\r\nContent-Length: 0\r\n\r\n`,
          close,
        );
    };
    const path = request.url,
      authorization = request.headers.authorization || "";
    const protocol = request.headers["sec-websocket-protocol"];
    // Require one explicit protocol, not an ambiguous client-selected fallback.
    if (
      request.method !== "GET" ||
      request.headers.upgrade?.toLowerCase() !== "websocket" ||
      !/^\/[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/.test(path) ||
      !["ocpp1.6", "ocpp2.0.1"].includes(protocol) ||
      !authorization.startsWith("Basic ") ||
      authorization.length > 512 ||
      request.headers["sec-websocket-version"] !== "13" ||
      !/^[A-Za-z0-9+/]{22}==$/.test(request.headers["sec-websocket-key"] || "")
    )
      return deny();
    // Leave room for established chargers and credential rechecks during an
    // authentication or CSMS outage. Saturated handshakes can retry later.
    if (pendingAdmissions >= admissionLimit) return deny(503);
    pendingAdmissions++;
    admissionPending = true;
    const identity = path.slice(1);
    async function admitted() {
      if (disconnected.signal.aborted) return false;
      const fingerprint = request.socket
        .getPeerCertificate()
        ?.fingerprint256?.replaceAll(":", "")
        .toLowerCase();
      const body = JSON.stringify({
        identity,
        protocol: protocol.slice(4),
        tls: true,
        certificate_sha256: fingerprint || null,
      });
      const ts = String(Math.floor(Date.now() / 1000)),
        nonce = randomUUID();
      const signature = createHmac("sha256", config.secret)
        .update(`${ts}\n${nonce}\n${authorization}\n${body}`)
        .digest("hex");
      try {
        const response = await fetch(auth, {
          method: "POST",
          redirect: "error",
          signal: AbortSignal.any([
            disconnected.signal,
            AbortSignal.timeout(5000),
          ]),
          headers: {
            "Content-Type": "application/json",
            Accept: "application/json",
            Authorization: authorization,
            "X-EV-Ingress-Time": ts,
            "X-EV-Ingress-Nonce": nonce,
            "X-EV-Ingress-Signature": signature,
          },
          body,
        });
        config.onAuthStatus?.(response.status);
        await response.body?.cancel();
        return response.status === 204;
      } catch (e) {
        if (!disconnected.signal.aborted) config.onAuthStatus?.(0);
        return false;
      }
    }
    if (!(await admitted())) return deny();
    if (socket.destroyed || disconnected.signal.aborted) return;
    // A pending upstream handshake has a fixed deadline. An admitted
    // reconnect may replace an established tunnel whose client disappeared
    // without closing TCP. The previous tunnel closes before a new one dials.
    const previous = activeIdentities.get(identity);
    if (previous && !previous.established) return deny(409);
    previous?.close();
    identityLease = { close, established: false };
    activeIdentities.set(identity, identityLease);
    const transport = upstream.protocol === "https:" ? https : http;
    proxy = transport.request(upstream, {
      method: "GET",
      path,
      headers: {
        Host: upstream.host,
        Upgrade: "websocket",
        Connection: "Upgrade",
        "Sec-WebSocket-Key": request.headers["sec-websocket-key"],
        "Sec-WebSocket-Version": "13",
        "Sec-WebSocket-Protocol": protocol,
      },
    });
    // ClientRequest's socket timeout does not cover DNS lookup or connecting.
    upstreamDeadline = setTimeout(close, 10000);
    upstreamDeadline.unref();
    proxy.on("error", close);
    proxy.on("response", (r) => {
      clearTimeout(upstreamDeadline);
      config.onUpstreamStatus?.(r.statusCode);
      r.destroy();
      deny(502);
    });
    proxy.on("upgrade", (response, source, sourceHead) => {
      clearTimeout(upstreamDeadline);
      if (socket.destroyed || disconnected.signal.aborted) {
        source.destroy();
        return;
      }
      remote = source;
      remote.on("error", close);
      remote.on("close", () => socket.destroy());
      if (response.statusCode !== 101 || response.headers.upgrade?.toLowerCase() !== "websocket") {
        return deny(502);
      }
      if (
        response.headers["sec-websocket-protocol"] !== protocol ||
        response.headers["sec-websocket-accept"] !==
          createHash("sha1")
            .update(
              request.headers["sec-websocket-key"] +
                "258EAFA5-E914-47DA-95CA-C5AB0DC85B11",
            )
            .digest("base64")
      ) {
        close();
        return;
      }
      identityLease.established = true;
      finishAdmission();
      socket.write(
        "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: " +
          response.headers["sec-websocket-accept"] +
          "\r\nSec-WebSocket-Protocol: " +
          protocol +
          "\r\n\r\n",
      );
      if (head.length) remote.write(head);
      if (sourceHead.length) socket.write(sourceHead);
      socket.pipe(remote);
      remote.pipe(socket);
      // Revocation closes existing transport; never invent a remote stop or bill.
      timer = setInterval(async () => {
        if (authPending) return;
        authPending = true;
        try {
          if (!(await admitted())) close();
        } finally {
          authPending = false;
        }
      }, config.recheckMs || 30000);
      timer.unref();
    });
    proxy.end();
  });
  return server;
}
module.exports = { createIngress };
if (require.main === module) {
  const secret = readFileSync(
    process.env.EV_INGRESS_SECRET_FILE,
    "utf8",
  ).trim();
  const server = createIngress({
    secret,
    authUrl: process.env.EV_INGRESS_AUTH_URL,
    upstreamUrl: process.env.EV_INGRESS_UPSTREAM_URL,
    key: readFileSync(process.env.EV_INGRESS_TLS_KEY_FILE),
    cert: readFileSync(process.env.EV_INGRESS_TLS_CERT_FILE),
    clientCa: process.env.EV_INGRESS_CLIENT_CA_FILE
      ? readFileSync(process.env.EV_INGRESS_CLIENT_CA_FILE)
      : undefined,
    localTest: process.env.EV_INGRESS_LOCAL_TEST === "1",
    admissionLimit: Number(process.env.EV_INGRESS_ADMISSION_LIMIT ?? 32),
  });
  const stop = () => {
    server.shutdown().catch(() => {
      process.exitCode = 1;
    });
  };
  process.once("SIGTERM", stop);
  process.once("SIGINT", stop);
  server.listen(
    Number(process.env.EV_INGRESS_PORT || 8443),
    process.env.EV_INGRESS_HOST || "127.0.0.1",
    () =>
      process.stdout.write(
        "TLS charger admission ready; credentials are never logged.\n",
      ),
  );
}
