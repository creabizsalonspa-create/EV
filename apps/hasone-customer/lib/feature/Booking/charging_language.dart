import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../../core/service/api_service/api_config.dart';
import '../../core/service/network/network_client.dart';

class ChargingLanguagePolicy extends ChangeNotifier
    with WidgetsBindingObserver {
  ChargingLanguagePolicy({Future<Object?> Function()? loadConfig})
    : _loadConfig = loadConfig ?? _loadPublicConfig {
    _preferenceReady = _loadPreference();
    WidgetsBinding.instance.addObserver(this);
    unawaited(refresh());
  }

  static const _preferenceKey = 'hasone.source_history.locale';
  final Future<Object?> Function() _loadConfig;
  late final Future<void> _preferenceReady;
  Future<void>? _pending;
  bool _arabicEnabled = false;
  bool _preferArabic = false;
  bool _saving = false;
  bool _disposed = false;
  int _generation = 0;
  int _revision = 0;
  bool _revisionAllowsArabic = false;

  bool get arabicEnabled => _arabicEnabled;
  bool get useArabic => _arabicEnabled && _preferArabic;
  bool get saving => _saving;

  Future<void> _loadPreference() async {
    try {
      final preferences = await SharedPreferences.getInstance();
      if (!_disposed) {
        _preferArabic = preferences.getString(_preferenceKey) == 'ar';
      }
    } catch (_) {
      // A missing preference leaves English selected.
    }
  }

  static Future<Object?> _loadPublicConfig() async {
    final client = NetworkClient(
      baseUrl: ApiConfig.baseUrl,
      onUnAuthorize: () {},
      commonHeaders: () => {'Accept': 'application/json'},
      connectTimeout: const Duration(seconds: 5),
      receiveTimeout: const Duration(seconds: 5),
    );
    final response = await client.getRequest(
      '/api/v1/regions',
      query: {'include': 'languages'},
    );
    return response.isSuccess ? response.responseData : null;
  }

  Future<void> refresh() async {
    final state = WidgetsBinding.instance.lifecycleState;
    if (_disposed || (state != null && state != AppLifecycleState.resumed)) {
      return;
    }
    final inFlight = _pending;
    if (inFlight != null) {
      await inFlight;
      return;
    }
    final request = _readConfig(++_generation);
    _pending = request;
    try {
      await request;
    } finally {
      if (identical(_pending, request)) _pending = null;
    }
  }

  Future<void> _readConfig(int generation) async {
    var revision = 0;
    var allowsArabic = false;
    try {
      final configuration = await _loadConfig().timeout(
        const Duration(seconds: 6),
      );
      if (configuration is Map && configuration['default_language'] == 'en') {
        final candidateRevision = configuration['revision'];
        final languages = configuration['enabled_languages'];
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
    await _preferenceReady;
    if (_disposed || generation != _generation) return;

    if (revision != 0 && revision < _revision) return;
    if (revision > _revision) {
      _revision = revision;
      _revisionAllowsArabic = allowsArabic;
    } else if (revision != 0 && !allowsArabic) {
      _revisionAllowsArabic = false;
    }
    _setArabicEnabled(revision != 0 && _revisionAllowsArabic);
  }

  Future<void> toggle() async {
    if (_disposed || !_arabicEnabled || _saving) return;
    final next = !_preferArabic;
    _saving = true;
    _preferArabic = next;
    notifyListeners();
    try {
      final preferences = await SharedPreferences.getInstance();
      await preferences.setString(_preferenceKey, next ? 'ar' : 'en');
    } catch (_) {
      // Keep the current in-memory selection if storage is unavailable.
    } finally {
      if (!_disposed) {
        _saving = false;
        notifyListeners();
      }
    }
  }

  void _setArabicEnabled(bool enabled) {
    if (_arabicEnabled == enabled) return;
    _arabicEnabled = enabled;
    notifyListeners();
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      unawaited(refresh());
    } else {
      _generation++;
      _pending = null;
      _setArabicEnabled(false);
    }
  }

  @override
  void dispose() {
    _disposed = true;
    WidgetsBinding.instance.removeObserver(this);
    super.dispose();
  }
}

class ChargingLanguageScope extends InheritedNotifier<ChargingLanguagePolicy> {
  const ChargingLanguageScope({
    super.key,
    required ChargingLanguagePolicy notifier,
    required super.child,
  }) : super(notifier: notifier);

  static ChargingLanguagePolicy? maybeOf(BuildContext context) => context
      .dependOnInheritedWidgetOfExactType<ChargingLanguageScope>()
      ?.notifier;
}
