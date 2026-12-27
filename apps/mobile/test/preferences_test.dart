import 'dart:async';
import 'dart:convert';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';
import 'package:creabiz_ev/preferences.dart';
import 'package:creabiz_ev/strings.dart';

class MemoryStore implements PreferenceStore {
  String? value;
  bool fail = false;
  bool failRead = false;
  int reads = 0;
  int writes = 0;
  @override
  Future<String?> read() async {
    reads++;
    if (failRead) throw StateError('Storage unavailable');
    return value;
  }
  @override
  Future<void> write(String value) async {
    writes++;
    if (fail) throw StateError('Storage unavailable');
    this.value = value;
  }
}

class DeferredStore implements PreferenceStore {
  final reading = Completer<String?>();
  final writing = Completer<void>();
  int reads = 0, writes = 0;
  String? requested;
  @override
  Future<String?> read() {
    reads++;
    return reading.future;
  }
  @override
  Future<void> write(String value) {
    writes++;
    requested = value;
    return writing.future;
  }
}

void main() {
  Future<dynamic> arabicEnabled() async => {
    'default_language': 'en',
    'enabled_languages': ['en', 'ar'],
    'revision': 1,
  };

  test(
    'older policy cannot override a current language decision',
    () async {
      final store = MemoryStore()..value = '{"theme":"light","locale":"ar"}';
      final prefs = AppPreferences(store);
      addTearDown(prefs.dispose);
      await prefs.load();

      Future<void> policy(int revision, bool enabled) =>
          prefs.refreshLanguages(() async => {
            'default_language': 'en',
            'enabled_languages': ['en', if (enabled) 'ar'],
            'revision': revision,
          });

      expect(prefs.locale.languageCode, 'en');
      expect(prefs.supportedLocales, [const Locale('en')]);
      await policy(3, true);
      await policy(2, false);
      expect(prefs.locale.languageCode, 'ar');
      expect(prefs.supportedLocales, [const Locale('en'), const Locale('ar')]);

      await policy(3, false);
      await policy(3, true);
      expect(prefs.locale.languageCode, 'en');
      expect(prefs.supportedLocales, [const Locale('en')]);
      await policy(4, true);
      expect(prefs.locale.languageCode, 'ar');

      await prefs.refreshLanguages(() async => null);
      expect(prefs.locale.languageCode, 'en');
      await policy(3, true);
      expect(prefs.locale.languageCode, 'en');
      await policy(4, true);
      expect(prefs.locale.languageCode, 'ar');
      expect(store.writes, 0);
    },
  );

  test(
    'pre-initialization writes cannot replace persisted appearance',
    () async {
      final store = MemoryStore()..value = '{"theme":"light","locale":"ar"}';
      final prefs = AppPreferences(store);
      addTearDown(prefs.dispose);
      await prefs.update(theme: ThemeMode.dark);
      expect(store.writes, 0);
      expect(prefs.ready, isFalse);
      await prefs.load();
      expect(prefs.theme, ThemeMode.light);
      expect(prefs.locale, const Locale('en'));
      await prefs.refreshLanguages(arabicEnabled);
      expect(prefs.locale, const Locale('ar'));
    },
  );

  test(
    'explicit retry recovers failed startup storage without repeated reads',
    () async {
      final store = MemoryStore()..failRead = true;
      final prefs = AppPreferences(store);
      addTearDown(prefs.dispose);
      await prefs.load();
      expect(prefs.ready, isTrue);
      expect(prefs.storageError, isTrue);
      store.failRead = false;
      store.value = '{"theme":"dark","locale":"ar"}';
      await prefs.load();
      expect(prefs.storageError, isFalse);
      expect(prefs.theme, ThemeMode.dark);
      expect(prefs.locale, const Locale('en'));
      await prefs.refreshLanguages(arabicEnabled);
      expect(prefs.locale, const Locale('ar'));
      await prefs.load();
      expect(store.reads, 2);
      expect(store.writes, 0);
    },
  );

  test(
    'startup read cannot race preference writes or repeat initialization',
    () async {
      final store = DeferredStore();
      final prefs = AppPreferences(store);
      addTearDown(prefs.dispose);
      final load = prefs.load();
      await prefs.load();
      await prefs.update(theme: ThemeMode.dark);
      expect(store.reads, 1);
      expect(store.writes, 0);
      store.reading.complete('{"theme":"light","locale":"ar"}');
      await load;
      expect(prefs.ready, isTrue);
      expect(prefs.theme, ThemeMode.light);
      expect(prefs.locale.languageCode, 'en');
      await prefs.refreshLanguages(arabicEnabled);
      expect(prefs.locale.languageCode, 'ar');
      final update = prefs.update(
        theme: ThemeMode.dark,
        locale: const Locale('en', 'US'),
      );
      await prefs.load();
      expect(store.reads, 1);
      expect(store.writes, 1);
      store.writing.complete();
      await update;
      expect(prefs.theme, ThemeMode.dark);
      expect(prefs.locale, const Locale('en'));
      expect(jsonDecode(store.requested!)['locale'], 'en');
    },
  );

  test(
    'disposed preference controller cannot publish delayed reads',
    () async {
      final store = DeferredStore();
      final prefs = AppPreferences(store);
      final load = prefs.load();
      prefs.dispose();
      store.reading.complete('{"theme":"dark","locale":"ar"}');
      await load;
      expect(prefs.theme, ThemeMode.system);
      expect(prefs.locale, const Locale('en'));
      expect(prefs.ready, isFalse);
      await prefs.update(theme: ThemeMode.dark);
      expect(store.writes, 0);
    },
  );

  test(
    'disposed controller cannot publish delayed write success',
    () async {
      final store = DeferredStore();
      final prefs = AppPreferences(store);
      final load = prefs.load();
      store.reading.complete(null);
      await load;
      final update = prefs.update(theme: ThemeMode.dark);
      expect(store.writes, 1);
      prefs.dispose();
      store.writing.complete();
      await update;
      expect(prefs.theme, ThemeMode.system);
    },
  );


  test(
    'device storage persists only validated appearance fields across controllers',
    () async {
      SharedPreferences.setMockInitialValues({});
      final first = AppPreferences(DevicePreferenceStore());
      await first.load();
      expect(first.theme, ThemeMode.system);
      await first.refreshLanguages(arabicEnabled);
      await first.update(theme: ThemeMode.dark, locale: const Locale('ar'));
      final restored = AppPreferences(DevicePreferenceStore());
      await restored.load();
      expect(restored.theme, ThemeMode.dark);
      expect(restored.locale.languageCode, 'en');
      expect(restored.supportedLocales, [const Locale('en')]);
      await restored.update(theme: ThemeMode.dark);
      await restored.update(locale: const Locale('ar'));
      expect(restored.locale.languageCode, 'en');
      await restored.refreshLanguages(arabicEnabled);
      expect(restored.locale.languageCode, 'ar');
      await restored.refreshLanguages(
        () async => {
          'default_language': 'en',
          'enabled_languages': ['en'],
          'revision': 2,
        },
      );
      expect(restored.locale.languageCode, 'en');
      await restored.refreshLanguages(arabicEnabled);
      expect(restored.locale.languageCode, 'en');
      await restored.refreshLanguages(
        () async => {
          'default_language': 'en',
          'enabled_languages': ['en', 'ar'],
          'revision': 2,
        },
      );
      expect(restored.locale.languageCode, 'en');
      await restored.refreshLanguages(
        () async => {
          'default_language': 'en',
          'enabled_languages': ['en', 'ar'],
          'revision': 3,
        },
      );
      expect(restored.locale.languageCode, 'ar');
      final stored = (await SharedPreferences.getInstance()).getString(
        DevicePreferenceStore.key,
      )!;
      expect((jsonDecode(stored) as Map).keys.toSet(), {'theme', 'locale'});
      await restored.update(
        theme: ThemeMode.system,
        locale: const Locale('en'),
      );
      final again = AppPreferences(DevicePreferenceStore());
      await again.load();
      expect(again.theme, ThemeMode.system);
      expect(again.locale.languageCode, 'en');
    },
  );
  test(
    'corrupt or unsupported stored values use safe defaults; failed writes are visible',
    () async {
      final store = MemoryStore()..value = '{broken';
      final preferences = AppPreferences(store);
      await preferences.load();
      expect(preferences.ready, isTrue);
      expect(preferences.theme, ThemeMode.system);
      store.fail = true;
      await preferences.update(theme: ThemeMode.dark);
      expect(preferences.storageError, isTrue);
      expect(preferences.theme, ThemeMode.system);
      expect(preferences.saving, isFalse);
      store.fail = false;
      await preferences.refreshLanguages(arabicEnabled);
      await preferences.update(locale: const Locale('ar'));
      expect(preferences.storageError, isFalse);
      expect(preferences.locale.languageCode, 'ar');
      final unsupported = AppPreferences(
        MemoryStore()..value = '{"theme":"unknown","locale":"xx"}',
      );
      await unsupported.load();
      expect(unsupported.theme, ThemeMode.system);
      expect(unsupported.locale.languageCode, 'en');
    },
  );
  test(
    'English and Arabic resource keys and interpolation contracts stay aligned',
    () {
      expect(EvStrings.ar.keys.toSet(), EvStrings.en.keys.toSet());
      final pattern = RegExp(r'\{[^}]+\}');
      for (final key in EvStrings.en.keys) {
        expect(
          pattern.allMatches(EvStrings.ar[key]!).map((m) => m[0]).toSet(),
          pattern.allMatches(EvStrings.en[key]!).map((m) => m[0]).toSet(),
          reason: key,
        );
      }
    },
  );
}
