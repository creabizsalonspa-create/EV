const { createPublicKey, verify } = require("node:crypto");

// A valid signature binds exact supplied bytes to the supplied key; it does
// not establish the reviewer's identity, authority or the truth of evidence.
function verifyReviewSignature(bytes, keyBytes, signature) {
  if (!Buffer.isBuffer(bytes) || !bytes.length || bytes.length > 256 * 1024 ||
      !Buffer.isBuffer(keyBytes) || keyBytes.length > 1024 ||
      !Buffer.isBuffer(signature) || signature.length !== 64) throw Error("invalid signature input");
  const pem = new TextDecoder("utf-8", { fatal: true }).decode(keyBytes).trim();
  if (!/^-----BEGIN PUBLIC KEY-----\r?\n[A-Za-z0-9+/=\r\n]+\r?\n-----END PUBLIC KEY-----$/.test(pem))
    throw Error("expected one SPKI public key");
  const key = createPublicKey(pem);
  if (key.asymmetricKeyType !== "ed25519") throw Error("expected Ed25519 public key");
  return verify(null, bytes, key, signature);
}

module.exports = { verifyReviewSignature };
