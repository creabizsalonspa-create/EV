"use strict";
const assert = require("node:assert/strict");
const { execFileSync } = require("node:child_process");
const { createHash, randomBytes } = require("node:crypto");
const { once } = require("node:events");
const { mkdtempSync, readFileSync, rmSync } = require("node:fs");
const http = require("node:http");
const net = require("node:net");
const { tmpdir } = require("node:os");
const { join } = require("node:path");
const { after, before, test } = require("node:test");
const tls = require("node:tls");
const { createIngress } = require("../services/charger-ingress/server.cjs");

let key;
let cert;

before(() => {
  const directory = mkdtempSync(join(tmpdir(), "ev-ingress-lifecycle-"));
  after(() => rmSync(directory, { recursive: true, force: true }));
  const keyPath = join(directory, "key.pem");
  const certPath = join(directory, "cert.pem");
  execFileSync("openssl", [
    "req", "-x509", "-newkey", "rsa:2048", "-nodes",
    "-keyout", keyPath, "-out", certPath, "-days", "1",
    "-subj", "/CN=localhost", "-addext", "subjectAltName=IP:127.0.0.1",
  ], { stdio: "pipe" });
  key = readFileSync(keyPath);
  cert = readFileSync(certPath);
});

async function listen(t, server) {
  const sockets = new Set();
  server.on("connection", (socket) => {
    sockets.add(socket);
    socket.once("close", () => sockets.delete(socket));
  });
  t.after(() => {
    for (const socket of sockets) socket.destroy();
    return new Promise((resolve) => server.close(resolve));
  });
  server.listen(0, "127.0.0.1");
  await once(server, "listening");
  return server.address().port;
}

async function ingress(t, auth, upstream, options = {}) {
  const [authPort, upstreamPort] = await Promise.all([
    listen(t, auth), listen(t, upstream),
  ]);
  return listen(t, createIngress({
    key,
    cert,
    secret: randomBytes(32).toString("hex"),
    authUrl: "http://127.0.0.1:" + authPort + "/admit",
    upstreamUrl: "http://127.0.0.1:" + upstreamPort,
    localTest: true,
    ...options,
  }));
}

async function connect(port, protocol, identity = "SyntheticCharger", password = "fixture", upgrade = "websocket") {
  const socket = tls.connect({ host: "127.0.0.1", port, ca: cert });
  await once(socket, "secureConnect");
  socket.write([
    "GET /" + identity + " HTTP/1.1",
    "Host: 127.0.0.1:" + port,
    "Connection: Upgrade",
    "Upgrade: " + upgrade,
    "Sec-WebSocket-Key: " + randomBytes(16).toString("base64"),
    "Sec-WebSocket-Version: 13",
    "Sec-WebSocket-Protocol: ocpp" + protocol,
    "Authorization: Basic " + Buffer.from(identity + ":" + password).toString("base64"),
    "", "",
  ].join("\r\n"));
  return socket;
}

function acceptUpgrade(request, source, frame = Buffer.alloc(0), upgrade = "websocket") {
  const accept = createHash("sha1")
    .update(request.headers["sec-websocket-key"] + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11")
    .digest("base64");
  const reply = Buffer.from([
    "HTTP/1.1 101 Switching Protocols",
    "Connection: Upgrade",
    "Upgrade: " + upgrade,
    "Sec-WebSocket-Protocol: " + request.headers["sec-websocket-protocol"],
    "Sec-WebSocket-Accept: " + accept,
    "", "",
  ].join("\r\n"));
  source.on("end", () => source.end());
  source.resume();
  source.write(Buffer.concat([reply, frame]));
}

async function status(socket) {
  let reply = "";
  for await (const chunk of socket.iterator({ destroyOnReturn: false })) {
    reply += chunk.toString();
    if (reply.includes("\r\n")) {
      assert.match(reply, /^HTTP\/1\.1 \d{3} /);
      return Number(reply.slice(9, 12));
    }
  }
  assert.fail("Connection ended before WebSocket handshake status");
}

for (const protocol of ["1.6", "2.0.1"]) {
  test("disconnect cancels pending admission for OCPP " + protocol, { timeout: 2500 }, async (t) => {
    const auth = http.createServer();
    const upstream = http.createServer();
    const authStarted = once(auth, "request");
    const port = await ingress(t, auth, upstream, { admissionLimit: 1 });
    const socket = await connect(port, protocol);
    const [request, response] = await authStarted;
    request.resume();
    const admissionClosed = once(response, "close");
    socket.destroy();
    await admissionClosed;
    assert.equal(response.writableEnded, false);

    const nextAdmission = once(auth, "request");
    const retry = await connect(port, protocol);
    const [nextRequest, nextResponse] = await nextAdmission;
    nextRequest.resume();
    nextResponse.writeHead(401).end();
    assert.equal(await status(retry), 401);
  });

  test("accepted OCPP " + protocol + " preserves upstream frames and closes both transports", { timeout: 2500 }, async (t) => {
    const auth = http.createServer((_, response) => response.writeHead(204).end());
    const upstream = http.createServer();
    const upgrade = once(upstream, "upgrade");
    const port = await ingress(t, auth, upstream);
    const socket = await connect(port, protocol);
    const [request, source] = await upgrade;
    assert.equal(request.headers.authorization, undefined);
    const sourceEnded = once(source, "end");
    const frame = Buffer.from([0x81, 0x02, 0x6f, 0x6b]);
    const received = [];
    socket.on("data", (chunk) => {
      received.push(chunk);
      if (Buffer.concat(received).includes(frame)) socket.destroy();
    });
    acceptUpgrade(request, source, frame);
    await sourceEnded;
    assert.deepEqual(Buffer.concat(received).subarray(-frame.length), frame);
  });
}

test("one charger owns its transport while mixed protocols connect and reconnect", { timeout: 4500 }, async (t) => {
  const auth = http.createServer((request, response) => {
    const valid = Buffer.from(request.headers.authorization.slice(6), "base64").toString().endsWith(":fixture");
    response.writeHead(valid ? 204 : 401).end();
  });
  const upstream = http.createServer();
  const attempted = [];
  upstream.on("upgrade", (request) => attempted.push(request.url));
  const port = await ingress(t, auth, upstream);

  const pending = once(upstream, "upgrade");
  const first = await connect(port, "1.6", "LegacyCharger");
  const legacy = await pending;
  assert.equal(await status(await connect(port, "1.6", "LegacyCharger")), 409);

  const peer = once(upstream, "upgrade");
  const second = await connect(port, "2.0.1", "CurrentCharger");
  const current = await peer;
  acceptUpgrade(...current.slice(0, 2));
  acceptUpgrade(...legacy.slice(0, 2));
  assert.deepEqual(await Promise.all([status(first), status(second)]), [101, 101]);
  assert.equal(await status(await connect(port, "1.6", "LegacyCharger", "denied")), 401);
  assert.equal(first.destroyed, false);

  const closed = Promise.all([once(legacy[1], "end"), once(first, "close")]);
  first.resume();
  const replacement = once(upstream, "upgrade");
  const reconnected = await connect(port, "1.6", "LegacyCharger");
  const renewed = await replacement;
  await closed;
  acceptUpgrade(...renewed.slice(0, 2));
  assert.equal(await status(reconnected), 101);
  assert.equal(second.destroyed, false);
  assert.deepEqual(attempted, ["/LegacyCharger", "/CurrentCharger", "/LegacyCharger"]);
  reconnected.destroy();
  second.destroy();
});

test("stalled upstream handshake releases the identity for a later attempt", { timeout: 15000 }, async (t) => {
  const auth = http.createServer((_, response) => response.writeHead(204).end());
  const upstream = http.createServer();
  const hanging = once(upstream, "upgrade");
  const port = await ingress(t, auth, upstream, { admissionLimit: 1 });
  const socket = await connect(port, "2.0.1");
  const [_, source] = await hanging;
  const sourceEnded = once(source, "end");
  const clientEnded = once(socket, "end");
  source.on("end", () => source.end());
  source.resume();
  socket.resume();
  await Promise.all([sourceEnded, clientEnded]);

  const replacement = once(upstream, "upgrade");
  const reconnected = await connect(port, "2.0.1");
  const [request, resumed] = await replacement;
  acceptUpgrade(request, resumed);
  assert.equal(await status(reconnected), 101);
  reconnected.destroy();
});

test("upstream rejection closes the response stream and returns 502", { timeout: 2500 }, async (t) => {
  const auth = http.createServer((_, response) => response.writeHead(204).end());
  const upstream = http.createServer();
  const upstreamClosed = new Promise((resolve) => {
    upstream.on("upgrade", (_, socket) => {
      socket.on("end", resolve);
      socket.on("error", () => {});
      socket.resume();
      socket.write("HTTP/1.1 503 Unavailable\r\nContent-Length: 999999\r\n\r\n");
    });
  });
  const port = await ingress(t, auth, upstream);
  const socket = await connect(port, "2.0.1");
  let reply = "";
  socket.on("data", (chunk) => { reply += chunk.toString(); });
  await Promise.all([once(socket, "end"), upstreamClosed]);
  assert.match(reply, /^HTTP\/1\.1 502 Rejected\r\n/);
});

for (const protocol of ["1.6", "2.0.1"]) {
  test("revoked active admission closes only the affected OCPP " + protocol + " tunnel", { timeout: 4000 }, async (t) => {
    let revoked = false;
    const decisions = [];
    const auth = http.createServer(async (request, response) => {
      let raw = "";
      for await (const part of request) raw += part;
      const body = JSON.parse(raw);
      const permitted = body.identity !== "RevocableCharger" || !revoked;
      decisions.push([body.identity, body.protocol, permitted]);
      response.writeHead(permitted ? 204 : 401).end();
    });
    const upstream = http.createServer();
    const port = await ingress(t, auth, upstream, { recheckMs: 50 });
    const waiting = once(upstream, "upgrade");
    const first = await connect(port, protocol, "RevocableCharger");
    const [request, source] = await waiting;
    acceptUpgrade(request, source);
    assert.equal(await status(first), 101);
    const peerWaiting = once(upstream, "upgrade");
    const otherProtocol = protocol === "1.6" ? "2.0.1" : "1.6";
    const peer = await connect(port, otherProtocol, "UnaffectedCharger");
    const [peerRequest, peerSource] = await peerWaiting;
    acceptUpgrade(peerRequest, peerSource);
    assert.equal(await status(peer), 101);
    const disconnected = Promise.all([once(source, "end"), once(first, "close")]);
    first.resume();
    revoked = true;
    await disconnected;
    assert.equal(peer.destroyed, false);
    assert.equal(peerSource.destroyed, false);
    assert.ok(decisions.some(([id, p, allowed]) => id === "RevocableCharger" && p === protocol && !allowed));
    assert.equal(await status(await connect(port, protocol, "RevocableCharger")), 401);
    assert.equal(peer.destroyed, false);
    peer.destroy();
  });
}

test("upstream rejection releases the same identity before the next admitted attempt", { timeout: 4000 }, async (t) => {
  const auth = http.createServer((_, response) => response.writeHead(204).end());
  const upstream = http.createServer();
  let attempts = 0;
  upstream.on("upgrade", (request, source) => {
    attempts++;
    if (attempts === 1) {
      source.on("error", () => {});
      source.resume();
      source.write("HTTP/1.1 503 Unavailable\r\nContent-Length: 0\r\n\r\n");
    } else {
      acceptUpgrade(request, source);
    }
  });
  const port = await ingress(t, auth, upstream);
  const failed = await connect(port, "1.6");
  assert.equal(await status(failed), 502);
  const replacement = await connect(port, "1.6");
  assert.equal(await status(replacement), 101);
  assert.equal(attempts, 2);
  failed.destroy();
  replacement.destroy();
});


test("shutdown aborts pending admission and both established protocol tunnels", { timeout: 4000 }, async (t) => {
  const auth = http.createServer(async (request, response) => {
    let raw = "";
    for await (const chunk of request) raw += chunk;
    if (JSON.parse(raw).identity === "PendingCharger") return;
    response.writeHead(204).end();
  });
  const upstream = http.createServer();
  const [authPort, upstreamPort] = await Promise.all([listen(t, auth), listen(t, upstream)]);
  const gateway = createIngress({
    key, cert, secret: randomBytes(32).toString("hex"),
    authUrl: "http://127.0.0.1:" + authPort + "/admit",
    upstreamUrl: "http://127.0.0.1:" + upstreamPort,
    localTest: true,
  });
  const port = await listen(t, gateway);
  const closed = [];
  for (const protocol of ["1.6", "2.0.1"]) {
    const waiting = once(upstream, "upgrade");
    const client = await connect(port, protocol, "Shutdown" + protocol.replaceAll(".", ""));
    const [request, source] = await waiting;
    acceptUpgrade(request, source);
    assert.equal(await status(client), 101);
    closed.push(once(client, "close"), once(source, "end"));
    client.resume();
  }
  const pending = once(auth, "request");
  const client = await connect(port, "2.0.1", "PendingCharger");
  const [, response] = await pending;
  closed.push(once(response, "close"), once(client, "close"));
  client.resume();
  const stopped = gateway.shutdown();
  assert.equal(gateway.shutdown(), stopped);
  await Promise.all([stopped, ...closed]);
  assert.equal(response.writableEnded, false);
  assert.equal(gateway.listening, false);
  await assert.rejects(async () => {
    const socket = tls.connect({ host: "127.0.0.1", port, ca: cert });
    await once(socket, "secureConnect");
    socket.destroy();
  }, { code: "ECONNREFUSED" });
});

test("mixed OCPP admissions shed load during backend stalls and recover", { timeout: 4500 }, async (t) => {
  let authCalls = 0;
  const auth = http.createServer(() => { authCalls++; });
  const upstream = http.createServer();
  const port = await ingress(t, auth, upstream, { admissionLimit: 1 });

  const firstAuth = once(auth, "request");
  const active = await connect(port, "1.6", "ActiveCharger");
  const [activeRequest, activeResponse] = await firstAuth;
  activeRequest.resume();
  const firstUpgrade = once(upstream, "upgrade");
  activeResponse.writeHead(204).end();
  const [activeUpgrade, activeSource] = await firstUpgrade;
  acceptUpgrade(activeUpgrade, activeSource);
  assert.equal(await status(active), 101);

  const stalledAuth = once(auth, "request");
  const stalled = await connect(port, "2.0.1", "PendingCharger");
  const [pendingRequest, pendingResponse] = await stalledAuth;
  pendingRequest.resume();
  assert.equal(await status(await connect(port, "1.6", "OtherCharger")), 503);
  assert.equal(authCalls, 2);

  const stalledUpgrade = once(upstream, "upgrade");
  pendingResponse.writeHead(204).end();
  const [, pendingSource] = await stalledUpgrade;
  assert.equal(await status(await connect(port, "1.6", "OtherCharger")), 503);
  assert.equal(authCalls, 2);

  const frame = Buffer.from([0x81, 0x02, 0x6f, 0x6b]);
  const received = once(active, "data");
  activeSource.write(frame);
  assert.deepEqual((await received)[0], frame);

  pendingSource.end("HTTP/1.1 503 Unavailable\r\nContent-Length: 0\r\n\r\n");
  assert.equal(await status(stalled), 502);

  const retryAuth = once(auth, "request");
  const retry = await connect(port, "1.6", "OtherCharger");
  const [retryRequest, retryResponse] = await retryAuth;
  retryRequest.resume();
  const retryUpgrade = once(upstream, "upgrade");
  retryResponse.writeHead(204).end();
  const [retryRequestToSource, retrySource] = await retryUpgrade;
  acceptUpgrade(retryRequestToSource, retrySource);
  assert.equal(await status(retry), 101);
  active.destroy();
  retry.destroy();
});

test("the ingress closes incomplete TLS and WebSocket handshakes", { timeout: 17000 }, async (t) => {
  let authCalls = 0;
  const auth = http.createServer((_, response) => {
    authCalls++;
    response.writeHead(401).end();
  });
  const upstream = http.createServer();
  const port = await ingress(t, auth, upstream);

  const transport = net.connect({ host: "127.0.0.1", port });
  const transportClosed = once(transport, "close");
  transport.resume();
  const upgrading = tls.connect({ host: "127.0.0.1", port, ca: cert });
  await once(upgrading, "secureConnect");
  upgrading.write("GET /SyntheticCharger HTTP/1.1\r\n");

  const [headerStatus] = await Promise.all([status(upgrading), transportClosed]);
  assert.equal(headerStatus, 408);
  assert.equal(authCalls, 0);
  assert.equal(await status(await connect(port, "2.0.1")), 401);
  assert.equal(authCalls, 1);
});

for (const protocol of ["1.6", "2.0.1"]) {
  test("reject non-WebSocket upgrades on either leg and recover OCPP " + protocol, { timeout: 4000 }, async (t) => {
    let authCalls = 0;
    const auth = http.createServer((request, response) => {
      authCalls++;
      request.resume();
      response.writeHead(204).end();
    });
    const upstream = http.createServer();
    let attempts = 0;
    upstream.on("upgrade", (request, socket) => {
      acceptUpgrade(request, socket, Buffer.alloc(0), ++attempts === 1 ? "h2c" : "WebSocket");
    });
    const port = await ingress(t, auth, upstream, { admissionLimit: 1 });
    const dial = upgrade => connect(port, protocol, "SyntheticCharger", "fixture", upgrade);
    assert.equal(await status(await dial("h2c")), 401);
    assert.equal(authCalls, 0);
    assert.equal(await status(await dial("websocket")), 502);
    const recovered = await dial("WebSocket");
    assert.equal(await status(recovered), 101);
    assert.equal(authCalls, 2);
    assert.equal(attempts, 2);
    recovered.destroy();
  });
}
