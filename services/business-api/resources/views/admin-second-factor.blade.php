<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>Administrator verification · Crea-Biz EV</title>
  <link rel="stylesheet" href="/platform.css">
  <link rel="stylesheet" href="/admin-second-factor.css">
  <script src="/locale-data.js" defer></script>
  <script src="/language-activation.js" defer></script>
  <script src="/locale.js" defer></script>
  <script src="/admin-second-factor.js" defer></script>
</head>
<body>
<main id="workspace" class="admin-factor-wrap">
  <section aria-labelledby="factor-title">
    <h1 id="factor-title"><span data-en="Administrator verification" data-ar="التحقق من هوية المشرف">Administrator verification</span></h1>
    <p>Required for administrator operations. Use a six-digit code from an authenticator app; this is not physical charger or payment authorization.</p>
    <p id="factor-status" role="status" aria-live="polite">Checking your administrator session…</p>
    <form id="factor-begin" hidden>
      <h2><span data-en="Enroll an authenticator" data-ar="إعداد تطبيق المصادقة">Enroll an authenticator</span></h2>
      <label><span data-en="Confirm account password" data-ar="تأكيد كلمة المرور">Confirm account password</span>
        <input name="password" type="password" autocomplete="current-password" required maxlength="128">
      </label>
      <button type="submit">Create private authenticator secret</button>
    </form>
    <section id="factor-secret" hidden aria-label="Authenticator setup secret">
      <p>Store this key privately in your authenticator app. It is shown only during enrollment. Do not share or screenshot it.</p>
      <p><strong>Manual setup key:</strong> <code id="factor-setup-key"></code></p>
      <form id="factor-confirm">
        <label><span data-en="Six-digit code" data-ar="رمز مكوّن من ٦ أرقام">Six-digit code</span>
          <input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" required>
        </label>
        <button type="submit">Confirm authenticator enrollment</button>
      </form>
    </section>
    <form id="factor-verify" hidden>
      <h2><span data-en="Verify your authenticator" data-ar="تحقق من تطبيق المصادقة">Verify your authenticator</span></h2>
      <label><span data-en="Six-digit code" data-ar="رمز مكوّن من ٦ أرقام">Six-digit code</span>
        <input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" required>
      </label>
      <button type="submit">Verify and open Admin workspace</button>
    </form>
    <form id="factor-rotate" hidden>
      <h2><span data-en="Replace authenticator backup codes" data-ar="استبدال رموز الاسترداد">Replace authenticator backup codes</span></h2>
      <p>Only use this while you still have your authenticator. All old recovery codes become invalid immediately; your authenticator device stays enrolled.</p>
      <label><span data-en="Confirm account password" data-ar="تأكيد كلمة المرور">Confirm account password</span>
        <input name="password" type="password" autocomplete="current-password" maxlength="128" required>
      </label>
      <label><span data-en="New six-digit authenticator code" data-ar="رمز تحقق جديد">New six-digit authenticator code</span>
        <input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" required>
      </label>
      <button type="submit">Replace all eight backup codes</button>
    </form>
    <section id="factor-recovery-codes" hidden aria-label="Private recovery codes">
      <h2><span data-en="Save these eight recovery codes now" data-ar="احتفظ برموز الاسترداد">Save these eight recovery codes now</span></h2>
      <p>These single-use codes are displayed only once. Save them in a secure password manager, separate from your authenticator device.</p>
      <pre id="factor-recovery-list" aria-label="Your one-time recovery codes"></pre>
      <button type="button" id="factor-codes-saved">I have securely saved these codes</button>
    </section>
    <form id="factor-recover" hidden>
      <h2><span data-en="Use a saved recovery code" data-ar="استخدام رمز الاسترداد">Use a saved recovery code</span></h2>
      <label><span data-en="20-character recovery code" data-ar="رمز الاسترداد">20-character recovery code</span>
        <input name="recovery_code" type="text" pattern="[a-fA-F0-9]{20}" minlength="20" maxlength="20" autocomplete="off" spellcheck="false" required>
      </label>
      <button type="submit">Use recovery code</button>
    </form>
    <form id="factor-reset" hidden>
      <h2>Replace your lost authenticator</h2>
      <p>A recovery code has been used. Confirm your account password to reset and enroll a replacement authenticator. Old codes will be invalidated.</p>
      <label><span data-en="Account password" data-ar="كلمة المرور">Account password</span>
        <input name="password" type="password" autocomplete="current-password" maxlength="128" required>
      </label>
      <button type="submit">Reset authenticator and enroll a new device</button>
    </form>
    <button id="factor-signout" type="button"><span data-en="Sign out" data-ar="تسجيل الخروج">Sign out</span></button>
  </section>
</main>
</body>
</html>
