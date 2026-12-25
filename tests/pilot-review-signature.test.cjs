const assert = require("node:assert/strict");
const { test } = require("node:test");
const { generateKeyPairSync, sign } = require("node:crypto");
const { verifyReviewSignature } = require("../scripts/pilot-review-signature.cjs");

const { publicKey, privateKey } = generateKeyPairSync("ed25519");
const pem = Buffer.from(publicKey.export({ type: "spki", format: "pem" }));
const bytes = Buffer.from('{"release":"synthetic","evidence":"original"}');
const signature = sign(null, bytes, privateKey);

test("review signature verifies exact original bytes", () => {
  assert.equal(verifyReviewSignature(bytes, pem, signature), true);
});

test("changed evidence, whitespace and unrelated keys cannot retain a valid signature", () => {
  for (const changed of [Buffer.from(bytes.toString().replace("original", "changed")), Buffer.concat([bytes, Buffer.from("\n")])]) {
    assert.equal(verifyReviewSignature(changed, pem, signature), false);
  }
  const unrelated = generateKeyPairSync("ed25519").publicKey;
  assert.equal(verifyReviewSignature(bytes, Buffer.from(unrelated.export({ type: "spki", format: "pem" })), signature), false);
});

test("malformed, private, non-Ed25519 and oversized inputs are rejected", () => {
  const rsa = generateKeyPairSync("rsa", { modulusLength: 2048 }).publicKey;
  for (const key of [Buffer.from([0xff]), Buffer.from("invalid"), Buffer.concat([pem, pem]),
    Buffer.from(privateKey.export({ type: "pkcs8", format: "pem" })),
    Buffer.from(rsa.export({ type: "spki", format: "pem" })), Buffer.alloc(1025)]) {
    assert.throws(() => verifyReviewSignature(bytes, key, signature));
  }
  for (const body of [Buffer.alloc(0), Buffer.alloc(256 * 1024 + 1), "not bytes"]) {
    assert.throws(() => verifyReviewSignature(body, pem, signature));
  }
  for (const invalid of [signature.subarray(1), Buffer.alloc(65), "not bytes"]) {
    assert.throws(() => verifyReviewSignature(bytes, pem, invalid));
  }
});

test("maximum bounded input remains eligible for exact-byte verification", () => {
  const body = Buffer.alloc(256 * 1024, 0x61);
  assert.equal(verifyReviewSignature(body, pem, sign(null, body, privateKey)), true);
});
