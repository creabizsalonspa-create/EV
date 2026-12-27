import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

abstract interface class PreferenceStore {
  Future<String?> read();
  Future<void> write(String value);
}

/// Only non-secret appearance settings belong here, never session credentials.
class DevicePreferenceStore implements PreferenceStore {
  static const key = 'creabiz.preferences.v1';
  @override
  Future<String?> read() async =>
      (await SharedPreferences.getInstance()).getString(key);
  @override
  Future<void> write(String value) async {
    if (!await (await SharedPreferences.getInstance()).setString(key, value)) {
      throw StateError('Preference write failed');
    }
  }
}

class AppPreferences extends ChangeNotifier {
  final PreferenceStore store;
  ThemeMode theme = ThemeMode.system;
  static const _english = Locale('en');
  static const _arabic = Locale('ar');
  Locale _preferredLocale = _english;
  bool _arabicEnabled = false;
  int _languageRefresh = 0;
  int _languageRevision = 0;
  bool _revisionAllowsArabic = false;
  Locale get locale => _arabicEnabled ? _preferredLocale : _english;
  List<Locale> get supportedLocales =>
      _arabicEnabled ? const [_english, _arabic] : const [_english];
  bool _disposed = false;
  bool _loading = false;
  void _notify() {
    if (!_disposed) notifyListeners();
  }

  bool ready = false;
  bool saving = false;
  bool storageError = false;
  AppPreferences(this.store);

  Future<void> load() async {
    if (_disposed || _loading || saving || (ready && !storageError)) return;
    _loading = true;
    try {
      final raw = await store.read();
      if (_disposed) return;
      storageError = false;
      if (raw != null) {
        try {
          final data = jsonDecode(raw);
          if (data is Map) {
            theme =
                ThemeMode.values
                    .where((v) => v.name == data['theme'])
                    .firstOrNull ??
                ThemeMode.system;
            _preferredLocale = data['locale'] == 'ar' ? _arabic : _english;
          }
        } on FormatException {
          /* Corrupt preferences fall back without blocking sign in. */
        }
      }
    } catch (_) {
      if (!_disposed) storageError = true;
    } finally {
      _loading = false;
      if (!_disposed) {
        ready = true;
        _notify();
      }
    }
  }

  Future<void> refreshLanguages(Future<dynamic> Function() fetch) async {
    if (_disposed) return;
    final generation = ++_languageRefresh;
    var revision = 0;
    var allowsArabic = false;
    try {
      final config = await fetch();
      if (config is Map && config['default_language'] == 'en') {
        final candidateRevision = config['revision'];
        final languages = config['enabled_languages'];
        if (candidateRevision is int &&
            candidateRevision > 0 &&
            candidateRevision <= 9007199254740991 &&
            languages is List &&
            languages.isNotEmpty &&
            languages[0] == 'en' &&
            (languages.length == 1 ||
                (languages.length == 2 && languages[1] == 'ar'))) {
          revision = candidateRevision;
          allowsArabic = languages.length == 2;
        }
      }
    } catch (_) {
      // English remains available when configuration cannot be verified.
    }
    if (_disposed || generation != _languageRefresh) return;
    // Older valid settings cannot replace a newer decision. A missing or
    // invalid response still falls back to English without changing revision.
    if (revision != 0 && revision < _languageRevision) return;
    if (revision > _languageRevision) {
      _languageRevision = revision;
      _revisionAllowsArabic = allowsArabic;
    } else if (revision != 0 && !allowsArabic) {
      _revisionAllowsArabic = false;
    }
    final enabled = revision != 0 && _revisionAllowsArabic;
    if (enabled == _arabicEnabled) return;
    _arabicEnabled = enabled;
    _notify();
  }

  Future<void> update({ThemeMode? theme, Locale? locale}) async {
    if (_disposed || !ready || _loading || saving) return;
    final nextTheme = theme ?? this.theme;
    final requestedLocale = locale == null ? null : Locale(locale.languageCode);
    if (requestedLocale != null &&
        !supportedLocales.contains(requestedLocale)) {
      return;
    }
    final nextLocale = requestedLocale ?? _preferredLocale;
    saving = true;
    _notify();
    if (_disposed) return;
    try {
      await store.write(
        jsonEncode({
          'theme': nextTheme.name,
          'locale': nextLocale.languageCode,
        }),
      );
      if (_disposed) return;
      this.theme = nextTheme;
      _preferredLocale = nextLocale;
      storageError = false;
    } catch (_) {
      if (!_disposed) storageError = true;
    } finally {
      saving = false;
      _notify();
    }
  }

  @override
  void dispose() {
    _disposed = true;
    super.dispose();
  }
}
