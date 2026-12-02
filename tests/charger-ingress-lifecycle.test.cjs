"use strict";
const assert = require("node:assert/strict");
const { execFileSync } = require("node:child_process");
const { createHash, randomBytes } = require("node:crypto");
const { once } = require("node:events");
const { mkdtempSync, readFileSync, rmSync } = require("node:fs");
const http = require("node:http");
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

async function ingress(t, auth, upstream, onServer = () => {}) {
  const [authPort, upstreamPort] = await Promise.all([
    listen(t, auth), listen(t, upstream),
  ]);
  const server = createIngress({
    key,
    cert,
    secret: randomBytes(32).toString("hex"),
    authUrl: "http://127.0.0.1:" + authPort + "/admit",
    upstreamUrl: "http://127.0.0.1:" + upstreamPort,
    localTest: true,
  });
  onServer(server);
  return listen(t, server);
}

async function connect(port, protocol, identity = "SyntheticCharger", password = "fixture") {
  const socket = tls.connect({ host: "127.0.0.1", port, ca: cert });
  await once(socket, "secureConnect");
  socket.write([
    "GET /" + identity + " HTTP/1.1",
    "Host: 127.0.0.1:" + port,
    "Connection: Upgrade",
    "Upgrade: websocket",
    "Sec-WebSocket-Key: " + randomBytes(16).toString("base64"),
    "Sec-WebSocket-Version: 13",
    "Sec-WebSocket-Protocol: ocpp" + protocol,
    "Authorization: Basic " + Buffer.from(identity + ":" + password).toString("base64"),
    "", "",
  ].join("\r\n"));
  return socket;
}

function acceptUpgrade(request, source, frame = Buffer.alloc(0)) {
  const accept = createHash("sha1")
    .update(request.headers["sec-websocket-key"] + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11")
    .digest("base64");
  const reply = Buffer.from([
    "HTTP/1.1 101 Switching Protocols",
    "Connection: Upgrade",
    "Upgrade: websocket",
    "Sec-WebSocket-Protocol: " + request.headers["sec-websocket-protocol"],
    "Sec-WebSocket-Accept: " + accept,
    "", "",
  ].join("\r\n"));
  source.on("end", () => source.end());
  source.resume();
  source.write(Buffer.concat([reply, frame]));
}

test("ingress shutdown closes a live tunnel and cancels a pending admission", { timeout: 3500 }, async (t) => {
  const auth = http.createServer((request, response) => {
    if (request.headers.authorization === "Basic " + Buffer.from("Live:fixture").toString("base64")) {
      response.writeHead(204).end();
      return;
    }
    request.resume();
  });
  const upstream = http.createServer();
  let server;
  const port = await ingress(t, auth, upstream, (instance) => { server = instance; });
  const upgraded = once(upstream, "upgrade");
  const live = await connect(port, "1.6", "Live");
  const [request, source] = await upgraded;
  acceptUpgrade(request, source);
  assert.equal(await status(live), 101);

  const admission = once(auth, "request");
  const pending = await connect(port, "2.0.1", "Pending");
  const [, response] = await admission;
  const drained = Promise.all([once(live, "close"), once(source, "close"),
    once(pending, "close"), once(response, "close")]);
  live.resume();
  pending.resume();
  const stopped = new Promise((resolve) => server.closeIngress(resolve));
  await Promise.all([drained, stopped]);
  assert.equal(response.writableEnded, false);
});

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
    const port = await ingress(t, auth, upstream);
    const socket = await connect(port, protocol);
    const [request, response] = await authStarted;
    request.resume();
    const admissionClosed = once(response, "close");
    socket.destroy();
    await admissionClosed;
    assert.equal(response.writableEnded, false);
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
  const port = await ingress(t, auth, upstream);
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
