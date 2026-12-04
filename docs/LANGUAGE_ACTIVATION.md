# Centralized language activation (owner directive 2026-12-04)

English is always enabled and the default. Arabic starts disabled. The persisted global
`platform_settings` row `arabic_enabled` is shared across regions and web/native clients;
there was no existing generic database-backed global settings table on the canonical base.
The existing regional configuration array remains unchanged, with additive response headers
`X-Enabled-Languages`, `X-Default-Language`, and `X-Language-Revision`.

## Agent 4 client contract

- Public GET `/api/config` (web) or `/api/v1/config` (native) returns
  `{"default_language":"en","enabled_languages":["en"],"arabic_enabled":false,"language_revision":1}`.
  When enabled, the array is ["en","ar"]. No redeployment or cached config is required.
- Super Admin → Settings → Language Management: authenticated cookie GET/PUT
  `/api/admin/settings/languages`. PUT JSON `{"arabic_enabled":true,"expected_revision":1}`;
  use current revision, refresh on 409, show existing MFA/authorization errors. English is
  read-only and not configurable. Changes increment revision and write existing audit_events.
- Start in English/LTR before config resolves, also on failed/malformed responses. Restore
  stored preferred Arabic only when the server permits it. Hide selection controls for
  disabled Arabic; reject local forced selection. Never overwrite saved preference merely
  because fallback is active. Refresh at startup, sign-in, normal configuration refresh
  and app resume; avoid stale out-of-order responses.
- Profile PATCH keeps existing `name` requirement; omit `locale` for unrelated updates
  (especially while Arabic is disabled). Explicit disabled Arabic selection returns 422.
  Existing user.locale remains the saved preference, not necessarily effective language.
  Registration accepts only an enabled explicit locale, otherwise defaults to en.
- Preserve all translations, RTL code, country and currency selection, tax/timezone
  settings and regional formatting. Update Arabic-focused tests to explicitly activate
  Arabic in disposable fixtures; do not remove tests or mark inventory items complete.
- Agent 4 owns web/Flutter integration (including Admin settings UI), not parallel
  backend changes. Test all client surfaces before coordinated canonical integration.

No production migration, deployment, external verification, or 312-inventory changes.
