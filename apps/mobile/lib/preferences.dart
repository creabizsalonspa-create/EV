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
  Locale get locale => _arabicEnabled ? _preferredLocale : _english;
  List<Locale> get supportedLocales =>
      _arabicEnabled ? const [_english, _arabic] : const [_english];
  bool _disposed = false;
  void _notify() {
    if (!_disposed) notifyListeners();
  }

  bool ready = false;
  bool saving = false;
  bool storageError = false;
  AppPreferences(this.store);

  Future<void> load() async {
    try {
      final raw = await store.read();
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
      storageError = true;
    }
    ready = true;
    _notify();
  }

  Future<void> refreshLanguages(Future<dynamic> Function() fetch) async {
    final generation = ++_languageRefresh;
    var enabled = false;
    try {
      final config = await fetch();
      if (config is Map && config['default_language'] == 'en') {
        final languages = config['enabled_languages'];
        enabled = languages is List &&
            languages.contains('en') && languages.contains('ar');
      }
    } catch (_) {
      // English remains available when configuration cannot be verified.
    }
    if (_disposed || generation != _languageRefresh || enabled == _arabicEnabled) {
      return;
    }
    _arabicEnabled = enabled;
    _notify();
  }

  Future<void> update({ThemeMode? theme, Locale? locale}) async {
    if (saving) return;
    final nextTheme = theme ?? this.theme;
    if (locale != null && !supportedLocales.contains(locale)) return;
    final nextLocale = locale ?? _preferredLocale;
    saving = true;
    _notify();
    try {
      await store.write(
        jsonEncode({
          'theme': nextTheme.name,
          'locale': nextLocale.languageCode,
        }),
      );
      this.theme = nextTheme;
      _preferredLocale = nextLocale;
      storageError = false;
    } catch (_) {
      storageError = true;
    }
    saving = false;
    _notify();
  }

  @override
  void dispose() {
    _disposed = true;
    super.dispose();
  }
}
