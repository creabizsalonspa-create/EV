<!doctype html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Language Management</title>
    <link rel="stylesheet" href="/platform.css">
</head>
<body>
<main>
    <p><a href="/#admin-settings" data-en="Back to Super Admin settings" data-ar="العودة إلى إعدادات المشرف العام">Back to Super Admin settings</a></p>
    <h1 data-en="Language Management" data-ar="إدارة اللغة">Language Management</h1>
    <p data-en="English is the default and is always enabled." data-ar="الإنجليزية هي اللغة الافتراضية وتظل مفعّلة دائمًا.">English is the default and is always enabled.</p>
    <form method="post" action="{{ route('admin.settings.languages.update') }}">
        @csrf
        @method('PUT')
        <input type="hidden" name="language_revision" value="{{ $configuration['language_revision'] }}">
        <label for="arabic-enabled" data-en="Arabic" data-ar="العربية">Arabic</label>
        <select id="arabic-enabled" name="arabic_enabled">
            <option value="0" @selected(!in_array('ar', $configuration['enabled_languages'], true)) data-en="Disabled" data-ar="معطّلة">Disabled</option>
            <option value="1" @selected(in_array('ar', $configuration['enabled_languages'], true)) data-en="Enabled" data-ar="مفعّلة">Enabled</option>
        </select>
        <button type="submit" data-en="Save language settings" data-ar="حفظ إعدادات اللغة">Save language settings</button>
    </form>
</main>
    <script src="/locale-data.js" defer></script>
    <script src="/locale.js" defer></script>
</body>
</html>
