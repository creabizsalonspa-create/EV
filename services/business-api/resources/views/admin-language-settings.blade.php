<section id="admin-settings" aria-labelledby="admin-settings-title" hidden>
    <h3 id="admin-settings-title" data-en="Settings" data-ar="الإعدادات">Settings</h3>
    <h4 data-en="Language management" data-ar="إدارة اللغات">Language management</h4>
    <p data-en="English is always enabled and is the default language." data-ar="الإنجليزية مفعّلة دائماً وهي اللغة الافتراضية.">English is always enabled and is the default language.</p>
    <p id="admin-language-status" role="status" aria-live="polite"></p>
    <form id="admin-language-form" hidden>
        <label>
            <input type="checkbox" name="arabic_enabled">
            <span data-en="Enable Arabic" data-ar="تفعيل العربية">Enable Arabic</span>
        </label>
        <button type="submit" data-en="Save language settings" data-ar="حفظ إعدادات اللغة">Save language settings</button>
    </form>
    <button id="admin-language-refresh" type="button" data-i18n="Refresh">Refresh</button>
</section>
<script src="/admin-language-settings.js" defer></script>
