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
  Locale locale = const Locale('en');
  bool _disposed = false;
  int _generation = 0;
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
    final generation = ++_generation;
    try {
      final raw = await store.read();
      if (_disposed || generation != _generation) return;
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
            locale = Locale(data['locale'] == 'ar' ? 'ar' : 'en');
          }
        } on FormatException {
          /* Corrupt preferences fall back without blocking sign in. */
        }
      }
    } catch (_) {
      if (!_disposed && generation == _generation) storageError = true;
    } finally {
      if (!_disposed && generation == _generation) {
        _loading = false;
        ready = true;
        _notify();
      }
    }
  }

  Future<void> update({ThemeMode? theme, Locale? locale}) async {
    if (_disposed || !ready || saving || _loading) return;
    final nextTheme = theme ?? this.theme;
    final requestedLocale = locale ?? this.locale;
    final nextLocale = Locale(requestedLocale.languageCode);
    if (!['en', 'ar'].contains(nextLocale.languageCode))
      throw ArgumentError('Unsupported locale');
    final generation = ++_generation;
    saving = true;
    _notify();
    if (_disposed || generation != _generation) return;
    try {
      await store.write(
        jsonEncode({
          'theme': nextTheme.name,
          'locale': nextLocale.languageCode,
        }),
      );
      if (_disposed || generation != _generation) return;
      this.theme = nextTheme;
      this.locale = nextLocale;
      storageError = false;
    } catch (_) {
      if (!_disposed && generation == _generation) storageError = true;
    } finally {
      if (!_disposed && generation == _generation) {
        saving = false;
        _notify();
      }
    }
  }

  @override
  void dispose() {
    _disposed = true;
    _generation++;
    super.dispose();
  }
}
