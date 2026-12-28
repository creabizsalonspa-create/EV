<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title data-en="Administrator verification · Crea-Biz EV" data-ar="التحقق من هوية المشرف · Crea-Biz EV">Administrator verification · Crea-Biz EV</title>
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
    <p data-en="Administrator operations require a six-digit code from an authenticator app. Charger commands and payments require separate authorization." data-ar="تتطلب عمليات المسؤول رمزاً من ستة أرقام من تطبيق المصادقة. تتطلب أوامر الشحن والمدفوعات تفويضاً منفصلاً.">Administrator operations require a six-digit code from an authenticator app. Charger commands and payments require separate authorization.</p>
    <p id="factor-status" role="status" aria-live="polite"><span data-en="Checking your administrator session…" data-ar="جارٍ التحقق من جلسة المسؤول…">Checking your administrator session…</span></p>
    <form id="factor-begin" hidden>
      <h2><span data-en="Enroll an authenticator" data-ar="إعداد تطبيق المصادقة">Enroll an authenticator</span></h2>
      <label><span data-en="Confirm account password" data-ar="تأكيد كلمة المرور">Confirm account password</span>
        <input name="password" type="password" autocomplete="current-password" required maxlength="128">
      </label>
      <button type="submit" data-en="Create private authenticator secret" data-ar="إنشاء مفتاح مصادقة خاص">Create private authenticator secret</button>
    </form>
    <section id="factor-secret" hidden aria-label="Authenticator setup secret" data-i18n-aria="Admin factor setup region">
      <p data-en="Store this key privately in your authenticator app. It is shown only during enrollment. Do not share or screenshot it." data-ar="احتفظ بالمفتاح داخل تطبيق المصادقة. يظهر أثناء الإعداد فقط. تجنّب مشاركته أو التقاط صورة له.">Store this key privately in your authenticator app. It is shown only during enrollment. Do not share or screenshot it.</p>
      <p><strong data-en="Manual setup key:" data-ar="مفتاح الإعداد اليدوي:">Manual setup key:</strong> <code id="factor-setup-key" dir="ltr"></code></p>
      <form id="factor-confirm">
        <label><span data-en="Six-digit code" data-ar="رمز مكوّن من ٦ أرقام">Six-digit code</span>
          <input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" required>
        </label>
        <button type="submit" data-en="Confirm authenticator enrollment" data-ar="تأكيد إعداد تطبيق المصادقة">Confirm authenticator enrollment</button>
      </form>
    </section>
    <form id="factor-verify" hidden>
      <h2><span data-en="Verify your authenticator" data-ar="تحقق من تطبيق المصادقة">Verify your authenticator</span></h2>
      <label><span data-en="Six-digit code" data-ar="رمز مكوّن من ٦ أرقام">Six-digit code</span>
        <input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" required>
      </label>
      <button type="submit" data-en="Verify and open Admin workspace" data-ar="التحقق وفتح مساحة عمل المسؤول">Verify and open Admin workspace</button>
    </form>
    <form id="factor-rotate" hidden>
      <h2><span data-en="Replace authenticator backup codes" data-ar="استبدال رموز الاسترداد">Replace authenticator backup codes</span></h2>
      <p data-en="Only use this while you still have your authenticator. All old recovery codes become invalid immediately; your authenticator device stays enrolled." data-ar="استخدم هذا الإجراء إذا كان تطبيق المصادقة ما زال متاحاً لديك. تُلغى جميع رموز الاسترداد القديمة فوراً، ويظل جهاز المصادقة مسجلاً.">Only use this while you still have your authenticator. All old recovery codes become invalid immediately; your authenticator device stays enrolled.</p>
      <label><span data-en="Confirm account password" data-ar="تأكيد كلمة المرور">Confirm account password</span>
        <input name="password" type="password" autocomplete="current-password" maxlength="128" required>
      </label>
      <label><span data-en="New six-digit authenticator code" data-ar="رمز تحقق جديد">New six-digit authenticator code</span>
        <input name="code" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" required>
      </label>
      <button type="submit" data-en="Replace all eight backup codes" data-ar="استبدال جميع رموز الاسترداد الثمانية">Replace all eight backup codes</button>
    </form>
    <section id="factor-recovery-codes" hidden aria-label="Private recovery codes" data-i18n-aria="Admin factor recovery region">
      <h2><span data-en="Save these eight recovery codes now" data-ar="احتفظ برموز الاسترداد">Save these eight recovery codes now</span></h2>
      <p data-en="These single-use codes are displayed only once. Save them in a secure password manager, separate from your authenticator device." data-ar="تظهر هذه الرموز المخصّصة للاستخدام مرة واحدة عند إصدارها فقط. احفظها في مدير كلمات مرور آمن بعيداً عن جهاز المصادقة.">These single-use codes are displayed only once. Save them in a secure password manager, separate from your authenticator device.</p>
      <pre id="factor-recovery-list" dir="ltr" aria-label="Your one-time recovery codes" data-i18n-aria="Admin factor recovery code list"></pre>
      <button type="button" id="factor-codes-saved" data-en="I have securely saved these codes" data-ar="حفظت هذه الرموز في مكان آمن">I have securely saved these codes</button>
    </section>
    <form id="factor-recover" hidden>
      <h2><span data-en="Use a saved recovery code" data-ar="استخدام رمز الاسترداد">Use a saved recovery code</span></h2>
      <label><span data-en="20-character recovery code" data-ar="رمز الاسترداد">20-character recovery code</span>
        <input name="recovery_code" type="text" pattern="[a-fA-F0-9]{20}" minlength="20" maxlength="20" autocomplete="off" spellcheck="false" required>
      </label>
      <button type="submit" data-en="Use recovery code" data-ar="استخدام رمز الاسترداد">Use recovery code</button>
    </form>
    <form id="factor-reset" hidden>
      <h2 data-en="Replace your lost authenticator" data-ar="استبدال تطبيق المصادقة المفقود">Replace your lost authenticator</h2>
      <p data-en="A recovery code has been used. Confirm your account password to reset and enroll a replacement authenticator. Old codes will be invalidated." data-ar="تم استخدام رمز استرداد. أكّد كلمة مرور حسابك لإعادة الضبط وإعداد تطبيق مصادقة بديل. ستُلغى الرموز القديمة.">A recovery code has been used. Confirm your account password to reset and enroll a replacement authenticator. Old codes will be invalidated.</p>
      <label><span data-en="Account password" data-ar="كلمة المرور">Account password</span>
        <input name="password" type="password" autocomplete="current-password" maxlength="128" required>
      </label>
      <button type="submit" data-en="Reset authenticator and enroll a new device" data-ar="إعادة ضبط المصادقة وإعداد جهاز جديد">Reset authenticator and enroll a new device</button>
    </form>
    <button id="factor-signout" type="button"><span data-en="Sign out" data-ar="تسجيل الخروج">Sign out</span></button>
    <button id="language" type="button" hidden>العربية</button>
  </section>
</main>
</body>
</html>
