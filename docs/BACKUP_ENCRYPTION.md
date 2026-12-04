# Offline authenticated backup encryption

`scripts/backup-secretstream.php` uses the standard libsodium secretstream
XChaCha20-Poly1305 API already present in the pinned PHP runtime. It never boots
Laravel or opens a network connection. It supports large backups with one MiB
plaintext chunks, randomized stream headers and an authenticated final record.

Invoke with PHP CLI: `php scripts/backup-secretstream.php encrypt INPUT OUTPUT KEY`
or replace `encrypt` with `decrypt`. Paths must be absolute canonical paths.
Input/key files must be unlinked regular files owned by the executing account,
with no group/world access. The key must contain exactly32random binary bytes;
never put key bytes in command arguments, environment variables or Git. The
output parent must be a private real directory owned by that account. Existing
outputs are never replaced. Completed output is mode0600 and published atomically
without overwriting another process's destination. Ordinary failures remove the
private pending file and publish no partial plaintext; interrupted/crashed jobs
may leave private pending files that an operator must remove deliberately.

The format binds a versioned header as associated data, length-bounds every
record, and requires a separate authenticated empty final record followed by
EOF. Wrong keys, modified/truncated/reordered/duplicated records, oversized
frames and appended bytes are rejected. This is a framing wrapper around the
standard library primitive, not a replacement cipher or a legal/compliance
certification. Cryptographic authenticity alone does not prove freshness,
source identity, retention, snapshot consistency or an authorized restore.

The existing disposable recovery drill encrypts both its actual pg_dump archive
and private-file archive with a separate ephemeral key, decrypts/compares their
bytes, rejects the unrelated HMAC key, and then restores the decrypted files.
The original archive-integrity/source-manifest and isolation gates remain in
force. Runtime tests run the actual helper in a read-only, unprivileged,
capability-dropped, network-disabled pinned container with only a private
run-owned scratch mount. No production backup or actual owner key is used.

The disposable CSMS PostGIS drill also encrypts its database dump with the
same helper and a separate run-local key. It restores the authenticated
decrypted copy, verifies the wrong-key failure leaves no output, and records
only plaintext and ciphertext archive hashes in exact-run evidence. This
proves the synthetic database restore path. CitrineOS schemas, RabbitMQ, and
coordinated cross-service recovery still require independent validation.

Production key custody/rotation/escrow, encrypted offsite storage, retention,
PITR/WAL and coordinated real-service restore remain independent unfinished
operational requirements. This tool and synthetic drill do not authorize a
production deployment or promote whole requirement9.1.10.

## Offline encrypted bundle manifest

Run `python3 scripts/backup-bundle.py seal --directory /private/backup-set --manifest-key /private/keys/manifest.key --backup-id backup-1 --source-sha <40-character-source-sha> --key-id key-1 --snapshot-epoch <UTC-epoch>` after independently staging the three encrypted archives named business.encrypted, private.encrypted and csms.encrypted. Use a separate 32-byte random manifest HMAC key in a private directory. Use the same independently recorded identity arguments with `verify` after copying the archive set and manifest to private storage. Never replace an existing manifest. The manifest binds ciphertext lengths and hashes to the declared source, backup and key identity; it checks format prefix and integrity, not successful decryption. It does not certify cross-service consistency or restore, enforce retention, or authorize any live operation. A real restore must still independently authenticate the ciphertext with the encryption keys, validate the underlying archives, and execute the isolated restore gates. Files must remain immutable and under exclusive operator control during sealing and verification.

## Read-only authentication

Use `php scripts/backup-secretstream.php verify INPUT - KEY` to authenticate
every encrypted frame and the final record without creating a plaintext file.
The literal dash is mandatory. This checks recoverability of the encrypted
stream, not database semantics or production restore acceptance.

The offline `backup-bundle.py authenticate` action combines exact manifest
verification with authentication of all three encrypted streams. It requires
a separate encryption key file and the original manifest identity arguments.
Neither this action nor `backup-retention.py` performs a database restore,
a coordinated snapshot, deletion, or external production activation.

## Offline bundle creation

`backup-create.py` accepts private, already staged `business.dump`,
`private.tar.gz`, and `csms.dump` archives, with separate key custody and
an explicit backup identity. It encrypts and authenticates each archive before
atomic no-replace directory publication on Linux. The source archives are
preserved. Interrupted runs may leave a private .creating-* directory; an
operator must inspect it before cleanup. Archive format checks are not database
restore validation. A post-publication filesystem sync failure requires manual
inspection before retry. No live database connections or coordinated snapshot
claims are made.

## Isolated recovery preparation

`backup-prepare.py` authenticates an existing backup and decrypts its three
archives into a separate owner-private recovery root. It validates private tar
contents with the existing bounded archive guard, never extracts them, checks
archive formats and fingerprints, and publishes a signed preparation receipt
with the archives atomically without replacement. The destination contains
plaintext: use an explicitly authorized encrypted recovery filesystem with
restricted access and operator-managed disposal. Interrupted jobs can leave
private scratch; inspect it before retry. The tool does not connect to a
server or execute SQL. PostgreSQL headers alone do not prove restorability;
actual isolated database restore, service consistency and acceptance remain
separate. No production readiness is asserted.

Run `backup-prepare.py verify` with the original encrypted source directory,
recovery root, manifest key and original identity arguments (no encryption
key). It verifies exact receipt bytes against the current archives and
original sealed source, rejecting unexpected files and detected changes.
The verification assumes trusted private storage and an uncompromised manifest
key. It is not evidence that a database was restored or is safe to activate.
