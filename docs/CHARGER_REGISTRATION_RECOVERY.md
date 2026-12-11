# Registration read-back recovery

For a prepared charger registration, the administrator creates source metadata once.
A verified creation response is retained before the separate authenticated read-back.
An interrupted or failed read-back leaves the registration in `requires_inspection`;
it does not enable charging or prove physical hardware acceptance.

The owned registration GET response contains:

- `retained_mutation_receipt_pending`: a retained creation acknowledgement is available
  for inspection, not a verified registration.
- `can_recover_readback`: an administrator-only action hint, not an authorization
  guarantee. The server independently revalidates original ownership and source authority.

The administrator can use the web recovery control or POST
`/api/vendor-ops/companies/{company}/chargers/{charger}/source-registration/{registration}/recover-readback`.
This only reads upstream metadata and may finalize the local registration receipt; it
never resends the source creation mutation or sends a charger command. A changed
source identity, credentials, configuration, or missing original acknowledgement
requires inspection. A successful repeated request returns the registered receipt.

Vendor web and native interfaces show the retained acknowledgement as pending
evidence, without recovery controls or raw receipt hashes. Following a confirmed
current registration GET, the web administration refreshes admission status.
Actual admission credentials and hardware authorization remain separate.

Do not retry an ambiguous creation, synthesize a receipt, or repoint a pending
registration to a replacement source. Production hardware acceptance requires
separate approved evidence.

The feature is staged; deploy only after the exact integration candidate passes its
required backend, browser, native and migration checks.
