import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';
import 'dart:math';
import 'session_vault.dart';

/// Non-secret operation identity; retained only for the current explicit form.
String operationKey() {
  final bytes = List<int>.generate(16, (_) => Random.secure().nextInt(256));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  final h = bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join();
  return '${h.substring(0, 8)}-${h.substring(8, 12)}-${h.substring(12, 16)}-${h.substring(16, 20)}-${h.substring(20)}';
}

class PrivateDocument {
  final Uint8List bytes;
  final String mime;
  const PrivateDocument(this.bytes, this.mime);
}

class ApiException implements Exception {
  final int status;
  final String message;
  final bool Function()? _expirationIsCurrent;
  const ApiException(
    this.status,
    this.message, {
    bool Function()? expirationIsCurrent,
  }) : _expirationIsCurrent = expirationIsCurrent;
  // The real client may invalidate the request's old fence before throwing.
  // This signal is valid only until another credential transition begins.
  bool get endsCurrentSession =>
      [401, 419].contains(status) && (_expirationIsCurrent?.call() ?? false);
  @override
  String toString() => message;
}

class Account {
  final int id;
  final String name;
  final String role;
  final bool emailVerified;
  Account.fromJson(Map<String, dynamic> json)
    : id = json['id'] as int,
      name = json['name'] as String,
      role = json['role'] as String,
      emailVerified = json['email_verified_at'] != null;
}

class Station {
  final int id;
  final String name;
  final String? country;
  final String connector;
  final String source;
  final int powerKw;
  final bool reservable;
  final String? reservationPolicy;
  final int? mappingId, evseNumber, connectorNumber;
  final double? distanceKm;
  final double? latitude, longitude;
  final bool favorite;
  final String timezone;
  final Map<String, dynamic>? information;
  final Map<String, dynamic>? reservationTerms;
  Station.fromJson(Map<String, dynamic> json)
    : latitude = double.tryParse('${json['latitude']}'),
      longitude = double.tryParse('${json['longitude']}'),
      id = json['id'] as int,
      name = json['name'] as String,
      country = json['country'] is String ? json['country'] as String : null,
      timezone = json['timezone'] as String? ?? 'UTC',
      reservationTerms = json['reservation_terms'] is Map ? Map<String,dynamic>.from(json['reservation_terms'] as Map) : null,
      information = json['information'] is Map ? Map<String, dynamic>.from(json['information'] as Map) : null,
      connector = json['connector_type'] as String,
      source = json['evidence'] as String,
      powerKw = json['power_kw'] as int,
      reservable = json['reservable'] == true,
      reservationPolicy = json['reservation_policy'] as String?,
      distanceKm = (json['distance_km'] as num?)?.toDouble(),
      favorite = json['is_favorite'] == true,
      mappingId = null,
      evseNumber = null,
      connectorNumber = null;
  Station.forConnector(Station parent, Map<String, dynamic> option)
    : timezone = parent.timezone,
      reservationTerms = option['reservation_terms'] is Map ? Map<String,dynamic>.from(option['reservation_terms'] as Map) : parent.reservationTerms,
      information = parent.information,
      latitude = parent.latitude,
      longitude = parent.longitude,
      favorite = parent.favorite,
      distanceKm = parent.distanceKm,
      id = parent.id,
      name = parent.name,
      country = parent.country,
      connector = option['connector_type'] as String,
      source = parent.source,
      powerKw = option['max_power_kw'] as int,
      reservable = option['reservable'] == true,
      reservationPolicy = 'canonical',
      mappingId = option['id'] as int,
      evseNumber = option['evse_number'] as int,
      connectorNumber = option['connector_number'] as int;
  Station.withFavorite(Station parent, this.favorite)
    : timezone = parent.timezone,
      reservationTerms = parent.reservationTerms,
      information = parent.information,
      latitude = parent.latitude,
      longitude = parent.longitude,
      id = parent.id,
      name = parent.name,
      country = parent.country,
      connector = parent.connector,
      source = parent.source,
      powerKw = parent.powerKw,
      reservable = parent.reservable,
      reservationPolicy = parent.reservationPolicy,
      mappingId = parent.mappingId,
      evseNumber = parent.evseNumber,
      connectorNumber = parent.connectorNumber,
      distanceKm = parent.distanceKm;
}

/// Native-only same-origin session client; persistence is opt-in and encrypted.
/// No mock stations, bearer shortcuts, certificate overrides or automatic replay.
class EvApi {
  final Uri base;
  final HttpClient _http;
  final Map<String, Cookie> _cookies = {};
  String? _csrf;
  final SessionVault? vault;
  bool _remembered = false;
  int _epoch = 0;
  // Synchronous, privacy-only invalidation signal. Every mounted native
  // financial document/report can clear old account data immediately when
  // an authenticated context changes, without polling or trusting an old
  // request to complete. The event has no cookie, user ID or token.
  final StreamController<int> _sessionEvents =
      StreamController<int>.broadcast(sync: true);
  Stream<int> get sessionEvents => _sessionEvents.stream;

  void _invalidateSessionGeneration() {
    _epoch++;
    if (!_sessionEvents.isClosed) _sessionEvents.add(_epoch);
  }

  // Block UI requests that could use an old account while credentials change.
  int? _authTransitionEpoch;
  String? _authTransitionOperation;
  Future<void> _vaultTail = Future.value();
  // Capture the authenticated context across secure-storage or UI awaits.
  bool Function() sessionFence() {
    final generation = _epoch;
    return () => generation == _epoch;
  }

  bool get canRemember => base.scheme == 'https' && vault != null;
  bool get remembered => _remembered;

  Future<T> _vaultOperation<T>(Future<T> Function() action) {
    final result = _vaultTail.then((_) => action());
    _vaultTail = result.then<void>((_) {}, onError: (_) {});
    return result;
  }

  bool _validCookie(Cookie c) {
    final domain = c.domain?.replaceFirst(RegExp(r'^\.'), '');
    return (domain == null ||
            domain == base.host ||
            base.host.endsWith('.$domain')) &&
        (c.path == null || c.path == '/' || c.path == '/api');
  }

  Future<void> forgetSession() async {
    // Invalidate pending saves before deletion; a late response cannot recreate it.
    _invalidateSessionGeneration();
    try {
      if (vault != null)
        await _vaultOperation(() => vault!.delete(base.origin));
      _remembered = false;
    } catch (_) {
      throw const SessionStorageException();
    }
  }

  // Call after confirmed server-side revocation. Never clear a newer login's jar.
  Future<void> forgetRevokedSession({void Function()? onCleared}) async {
    final revokedEpoch = _epoch + 1;
    try {
      await forgetSession();
    } finally {
      if (_epoch == revokedEpoch) {
        _cookies.clear();
        _csrf = null;
        onCleared?.call();
      }
    }
  }

  Future<bool> rememberSession() async {
    if (!canRemember) return false;
    final epoch = _epoch;
    final now = DateTime.now().toUtc();
    // Persist only server-expiring, secure, HTTP-only credentials, never XSRF.
    final cookies = _cookies.values
        .where(
          (c) =>
              c.httpOnly &&
              c.secure &&
              _validCookie(c) &&
              c.expires != null &&
              c.expires!.isAfter(now),
        )
        .toList();
    if (cookies.isEmpty) {
      if (_remembered) await forgetSession();
      return false;
    }
    final expires = cookies
        .map((c) => c.expires!.toUtc())
        .reduce((a, b) => a.isBefore(b) ? a : b);
    final ceiling = now.add(const Duration(hours: 24));
    final value = jsonEncode({
      'version': 1,
      'origin': base.origin,
      'saved_at': now.toIso8601String(),
      'expires': (expires.isBefore(ceiling) ? expires : ceiling)
          .toIso8601String(),
      'cookies': cookies.map((c) => c.toString()).toList(),
    });
    try {
      final saved = await _vaultOperation(() async {
        if (epoch != _epoch) return false;
        await vault!.write(base.origin, value);
        return epoch == _epoch;
      });
      if (saved) _remembered = true;
      return saved;
    } catch (_) {
      // A platform write may have completed before reporting an error. Remove
      // any snapshot; if removal also fails, retain the conservative state so
      // logout cannot claim the device credential was deleted.
      try {
        await forgetSession();
      } on SessionStorageException {
        _remembered = true;
      }
      throw const SessionStorageException();
    }
  }

  Future<Account?> restoreSession() async {
    if (!canRemember) return null;
    // A logout, new sign-in or app shutdown can invalidate a vault read while
    // secure storage is still responding. Never rehydrate stale credentials.
    final restoreEpoch = _epoch;
    String? raw;
    try {
      raw = await _vaultOperation(() => vault!.read(base.origin));
    } catch (_) {
      // A newer logout/identity supersedes even a failed platform read.
      // Do not show an obsolete Keychain error on the next account's screen.
      if (restoreEpoch != _epoch) return null;
      throw const SessionStorageException();
    }
    if (restoreEpoch != _epoch) return null;
    if (raw == null) return null;
    final now = DateTime.now().toUtc();
    try {
      if (raw.length > 65536) throw const FormatException();
      final data = jsonDecode(raw);
      final saved = DateTime.parse(data['saved_at'] as String).toUtc();
      final expiry = DateTime.parse(data['expires'] as String).toUtc();
      if (data['version'] != 1 ||
          data['origin'] != base.origin ||
          !expiry.isAfter(now) ||
          saved.isAfter(now.add(const Duration(minutes: 1))) ||
          expiry.isAfter(saved.add(const Duration(hours: 24))))
        throw const FormatException();
      final values = data['cookies'] as List;
      if (values.isEmpty || values.length > 16) throw const FormatException();
      final cookies = values
          .map((v) => Cookie.fromSetCookieValue(v as String))
          .toList();
      if (cookies.any(
        (c) =>
            !c.httpOnly ||
            !c.secure ||
            !_validCookie(c) ||
            c.expires == null ||
            !c.expires!.isAfter(now),
      ))
        throw const FormatException();
      _cookies.clear();
      for (final cookie in cookies) {
        _cookies[cookie.name] = cookie;
      }
    } catch (_) {
      // Do not delete a newer login's credentials on a stale restore.
      if (restoreEpoch != _epoch) return null;
      await forgetSession();
      // Deletion can await Keychain/Keystore. Never clear a new identity
      // that started signing in while the old snapshot was being removed.
      if (_epoch != restoreEpoch + 1) return null;
      _cookies.clear();
      _csrf = null;
      return null;
    }
    if (restoreEpoch != _epoch) return null;
    try {
      final current = Account.fromJson(
        Map<String, dynamic>.from(await request('me') as Map),
      );
      if (restoreEpoch != _epoch) return null;
      if (!['customer', 'vendor'].contains(current.role)) {
        await signOut();
        return null;
      }
      await csrf();
      if (restoreEpoch != _epoch) return null;
      await rememberSession();
      // An explicit forgetSession() between a save and response must not
      // surface the previously authenticated account to the UI.
      if (restoreEpoch != _epoch) return null;
      return current;
    } on ApiException catch (e) {
      if (restoreEpoch != _epoch) return null;
      _cookies.clear();
      _csrf = null;
      if ([401, 419].contains(e.status)) return null;
      rethrow;
    }
  }

  EvApi(this.base, {HttpClient? http, this.vault})
    : _http = http ?? HttpClient() {
    const release = bool.fromEnvironment('dart.vm.product');
    final loopback = ['localhost', '127.0.0.1', '::1'].contains(base.host);
    if (base.host.isEmpty ||
        base.userInfo.isNotEmpty ||
        base.hasQuery ||
        base.hasFragment ||
        (base.scheme != 'https' && (release || !loopback)) ||
        (base.path.isNotEmpty && base.path != '/')) {
      throw ArgumentError(
        'Use an HTTPS service origin; debug HTTP is loopback-only.',
      );
    }
    _http.connectionTimeout = const Duration(seconds: 15);
  }

  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) => _request(path, method: method, body: body, query: query);

  Future<dynamic> uploadDocument(
    String path, {
    required String kind,
    required Uint8List bytes,
    required String mime,
    required String key,
  }) {
    if (!['trade_license', 'identity', 'agreement'].contains(kind) ||
        !['application/pdf', 'image/png', 'image/jpeg'].contains(mime) ||
        bytes.isEmpty ||
        bytes.length > 5 * 1024 * 1024)
      throw const ApiException(422, 'Select a PDF, PNG or JPEG up to5 MB.');
    if (!RegExp(r'^[a-zA-Z0-9-]{1,100}$').hasMatch(key))
      throw ArgumentError('Invalid operation identity');
    final boundary = 'ev' + operationKey().replaceAll('-', '');
    final extension = {
      'application/pdf': 'pdf',
      'image/png': 'png',
      'image/jpeg': 'jpg',
    }[mime];
    final body = BytesBuilder(copy: false)
      ..add(
        utf8.encode(
          '--$boundary\r\nContent-Disposition: form-data; name="kind"\r\n\r\n$kind\r\n--$boundary\r\nContent-Disposition: form-data; name="idempotency_key"\r\n\r\n$key\r\n--$boundary\r\nContent-Disposition: form-data; name="document"; filename="document.$extension"\r\nContent-Type: $mime\r\n\r\n',
        ),
      )
      ..add(bytes)
      ..add(utf8.encode('\r\n--$boundary--\r\n'));
    return _request(
      path,
      method: 'POST',
      uploadBytes: body.takeBytes(),
      uploadType: 'multipart/form-data; boundary=$boundary',
    );
  }

  Future<dynamic> uploadCaseEvidence(
    int caseId, {
    required String kind,
    required Uint8List bytes,
    required String mime,
    required String key,
  }) {
    if (caseId < 1 ||
        ![
          'service_record',
          'receipt',
          'correspondence',
          'other',
        ].contains(kind) ||
        !['application/pdf', 'image/png', 'image/jpeg'].contains(mime) ||
        bytes.isEmpty ||
        bytes.length > 4 * 1024 * 1024 ||
        !RegExp(r'^[a-zA-Z0-9-]{1,100}$').hasMatch(key))
      throw const ApiException(422, 'Unsupported private evidence.');
    final boundary = 'ev' + operationKey().replaceAll('-', '');
    final extension = {
      'application/pdf': 'pdf',
      'image/png': 'png',
      'image/jpeg': 'jpg',
    }[mime];
    final body = BytesBuilder(copy: false)
      ..add(
        utf8.encode(
          '--$boundary\r\nContent-Disposition: form-data; name="kind"\r\n\r\n$kind\r\n--$boundary\r\nContent-Disposition: form-data; name="consent"\r\n\r\n1\r\n--$boundary\r\nContent-Disposition: form-data; name="idempotency_key"\r\n\r\n$key\r\n--$boundary\r\nContent-Disposition: form-data; name="document"; filename="evidence.$extension"\r\nContent-Type: $mime\r\n\r\n',
        ),
      )
      ..add(bytes)
      ..add(utf8.encode('\r\n--$boundary--\r\n'));
    return _request(
      'commercial/cases/$caseId/evidence',
      method: 'POST',
      uploadBytes: body.takeBytes(),
      uploadType: 'multipart/form-data; boundary=$boundary',
    );
  }

  Future<PrivateDocument> downloadDiagnosticLog(String path) async {
    if (!RegExp(
      r'^vendor-ops/companies/[1-9][0-9]*/chargers/[1-9][0-9]*/diagnostic-logs/[1-9][0-9]*/download$',
    ).hasMatch(path))
      throw ArgumentError('Invalid diagnostic path');
    final doc =
        await _request(
              path,
              binary: true,
              binaryTypes: const ['application/octet-stream'],
              binaryLimit: 524288,
            )
            as PrivateDocument;
    if (doc.bytes.isEmpty || doc.bytes.length > 524288)
      throw const ApiException(502, 'Invalid diagnostic file size');
    return doc;
  }

  Future<PrivateDocument> downloadOperationalAnalytics(
    String path,
    Map<String, String> query,
  ) async =>
      await _request(path, query: query, binary: true) as PrivateDocument;

  Future<PrivateDocument> downloadFinancialAnalytics(
    Map<String, String> query,
  ) async =>
      await _request('financial/analytics/pdf', query: query, binary: true)
          as PrivateDocument;

  Future<PrivateDocument> downloadDocument(String path) async =>
      await _request(path, binary: true) as PrivateDocument;

  /// The same authenticated, owner-scoped and bounded page as the JSON
  /// vendor earnings list. Never collect money or write a CSV onto a device.
  Future<PrivateDocument> downloadVendorEarningsPage(
    int vendorId, {
    required String currency,
    required int page,
    int perPage = 20,
  }) async {
    if (vendorId < 1 ||
        vendorId > 9007199254740991 ||
        !RegExp(r'^[A-Z]{3}$').hasMatch(currency) ||
        page < 1 || page > 10000 ||
        perPage < 1 || perPage > 25) {
      throw ArgumentError('Invalid private earnings page.');
    }
    return await _request(
          'commercial/vendors/$vendorId/earnings/export',
          query: {
            'currency': currency,
            'page': '$page',
            'per_page': '$perPage',
          },
          binary: true,
          binaryTypes: const ['text/csv'],
          binaryLimit: 65536,
        )
        as PrivateDocument;
  }

  Future<PrivateDocument> downloadVendorSettlementPage(
    Map<String, String> query,
  ) async =>
      await _request(
            'commercial/settlements/export',
            query: query,
            binary: true,
            binaryTypes: const ['text/csv'],
            binaryLimit: 65536,
          )
          as PrivateDocument;

  /// Same authenticated issuance-date scope as the accepted revenue report.
  Future<PrivateDocument> downloadVendorRevenueCohort(
    int vendorId, {
    required String currency,
    required String from,
    required String to,
  }) async {
    DateTime? date(String value) {
      if (!RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(value)) return null;
      final result = DateTime.tryParse('${value}T00:00:00Z');
      return result != null &&
          result.toIso8601String().substring(0, 10) == value ? result : null;
    }
    final first = date(from), last = date(to);
    if (vendorId < 1 || vendorId > 9007199254740991 ||
        !RegExp(r'^[A-Z]{3}$').hasMatch(currency) ||
        first == null || last == null || last.isBefore(first) ||
        last.difference(first).inDays > 92) {
      throw ArgumentError('Invalid private revenue cohort export.');
    }
    return await _request(
      'commercial/vendors/$vendorId/revenue-cohorts/export',
      query: {'currency': currency, 'from': from, 'to': to},
      binary: true,
      binaryTypes: const ['text/csv'],
      binaryLimit: 65536,
    ) as PrivateDocument;
  }

  /// Same authenticated, bounded scope as the displayed internal audit.
  Future<PrivateDocument> downloadInvoiceAuditPage(Map<String, String> query) async {
    final page = int.tryParse(query['page'] ?? '');
    if (page == null || page < 1 || page > 10000 ||
        query['per_page'] != '20' ||
        !RegExp(r'^[A-Z]{3}$').hasMatch(query['currency'] ?? '') ||
        (query.containsKey('expected_snapshot_id') &&
            !RegExp(r'^[a-f0-9]{64}$').hasMatch(query['expected_snapshot_id']!)) ||
        query.keys.any((key) => !const ['currency', 'page', 'per_page', 'from', 'to', 'expected_snapshot_id'].contains(key))) {
      throw ArgumentError('Invalid private audit export scope.');
    }
    return await _request('finance/reconciliation-audit/export',
      query: query, binary: true, binaryTypes: const ['text/csv'],
      binaryLimit: 65536) as PrivateDocument;
  }

  /// Export the exact reviewed audit snapshot as a private PDF.
  Future<PrivateDocument> downloadInvoiceAuditPdf(Map<String, String> query) async {
    final page = int.tryParse(query['page'] ?? '');
    if (page == null || page < 1 || page > 10000 || query['per_page'] != '20' ||
        !RegExp(r'^[A-Z]{3}$').hasMatch(query['currency'] ?? '') ||
        !RegExp(r'^[a-f0-9]{64}$').hasMatch(query['expected_snapshot_id'] ?? '') ||
        !['en', 'ar'].contains(query['locale']) ||
        query.keys.any((key) => !const ['currency', 'page', 'per_page', 'from', 'to',
          'locale', 'expected_snapshot_id'].contains(key))) {
      throw ArgumentError('Invalid private audit PDF scope.');
    }
    return await _request('finance/reconciliation-audit/pdf', query: query,
      binary: true, binaryTypes: const ['application/pdf'],
      binaryLimit: 5 * 1024 * 1024) as PrivateDocument;
  }

  Future<PrivateDocument> downloadPartnerBilling(
    int providerId,
    Map<String, String> query,
  ) async {
    if (providerId < 1) throw ArgumentError('Invalid provider');
    return await _request(
          'ocpi/providers/$providerId/billing-reconciliation/pdf',
          query: query,
          binary: true,
        )
        as PrivateDocument;
  }

  Future<dynamic> _request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
    Uint8List? uploadBytes,
    String? uploadType,
    bool binary = false,
    int binaryLimit = 5 * 1024 * 1024,
    List<String> binaryTypes = const [
      'application/pdf',
      'image/png',
      'image/jpeg',
    ],
    bool internalAuthHandshake = false,
  }) async {
    if (!RegExp(r'^[a-z0-9/-]+$').hasMatch(path)) {
      throw ArgumentError('Invalid API path');
    }
    // Only this client's private handshake calls may pass the transition
    // fence. Path matching alone would allow external UI requests to send
    // another login, logout or CSRF request before old credentials are erased.
    final allowedHandshake = internalAuthHandshake &&
        ((_authTransitionOperation == 'login' &&
                ((path == 'csrf' && method == 'GET') ||
                    ((path == 'login' || path == 'register') &&
                        method == 'POST'))) ||
            (_authTransitionOperation == 'logout' &&
                path == 'logout' &&
                method == 'POST'));
    if (_authTransitionEpoch == _epoch && !allowedHandshake) {
      throw const ApiException(409, 'Session changed.');
    }
    final epoch = _epoch;
    try {
      _cookies.removeWhere(
        (_, c) => c.expires != null && !c.expires!.isAfter(DateTime.now()),
      );
      final req = await _http.openUrl(
        method,
        base
            .resolve('/api/$path')
            .replace(queryParameters: query.isEmpty ? null : query),
      );
      if (epoch != _epoch) {
        req.abort(const ApiException(409, 'Session changed.'));
        throw const ApiException(409, 'Session changed.');
      }
      req.followRedirects = false;
      req.headers.set(HttpHeaders.acceptHeader, 'application/json');
      req.headers.contentType = uploadType == null
          ? ContentType.json
          : ContentType.parse(uploadType);
      req.cookies.addAll(
        _cookies.values.where(
          (cookie) => !cookie.secure || base.scheme == 'https',
        ),
      );
      if (_csrf != null) req.headers.set('X-CSRF-TOKEN', _csrf!);
      if (uploadBytes != null) {
        req.contentLength = uploadBytes.length;
        req.add(uploadBytes);
      } else if (body != null)
        req.write(jsonEncode(body));
      final response = await req.close().timeout(const Duration(seconds: 25));
      if (epoch != _epoch) {
        await response.drain<void>();
        throw const ApiException(409, 'Session changed.');
      }
      for (final cookie in response.cookies) {
        if (!_validCookie(cookie)) continue;
        if ((cookie.maxAge != null && cookie.maxAge! <= 0) ||
            (cookie.expires?.isBefore(DateTime.now()) ?? false)) {
          _cookies.remove(cookie.name);
        } else {
          _cookies[cookie.name] = cookie;
        }
      }
      final chunks = BytesBuilder(copy: false);
      await for (final chunk in response.timeout(const Duration(seconds: 25))) {
        if (chunks.length + chunk.length >
            (binary ? binaryLimit : 8 * 1024 * 1024))
          throw const ApiException(502, 'Response exceeds the supported size.');
        chunks.add(chunk);
      }
      final bytes = chunks.takeBytes();
      // Logout/forget may run while a response body is streaming. Recheck
      // before returning private data or scheduling a rotated-cookie save.
      if (epoch != _epoch) {
        throw const ApiException(409, 'Session changed.');
      }
      if ([401, 419].contains(response.statusCode)) {
        final invalidatedEpoch = epoch + 1;
        _cookies.clear();
        _csrf = null;
        try {
          await forgetSession();
        } on SessionStorageException {
          // Remote authentication has failed, but the encrypted credential
          // may still be on the device. Do not falsely mark it as erased.
          // The next explicit sign-in/logout must retry secure deletion.
        }
        throw ApiException(
          response.statusCode,
          'Your session ended. Please sign in again.',
          expirationIsCurrent: () => _epoch == invalidatedEpoch,
        );
      }
      if (_remembered &&
          response.statusCode >= 200 &&
          response.statusCode < 300)
        await rememberSession();
      if (epoch != _epoch) throw const ApiException(409, 'Session changed.');
      if (binary && response.statusCode >= 200 && response.statusCode < 300) {
        final mime = response.headers.contentType?.mimeType;
        if (!binaryTypes.contains(mime))
          throw const ApiException(502, 'Unsupported private document type.');
        return PrivateDocument(bytes, mime!);
      }
      final text = utf8.decode(bytes, allowMalformed: true);
      if (response.statusCode == 204) return null;
      dynamic data;
      try {
        data = jsonDecode(text);
      } on FormatException {
        throw ApiException(
          response.statusCode,
          'The service returned an unreadable response.',
        );
      }
      if (response.statusCode < 200 || response.statusCode >= 300) {
        throw ApiException(
          response.statusCode,
          data is Map
              ? (data['message'] as String? ?? 'Request failed.')
              : 'Request failed.',
        );
      }
      return data;
    } on TimeoutException {
      throw const ApiException(
        0,
        'Connection timed out. Refresh before trying an action again.',
      );
    } on SocketException {
      throw const ApiException(0, 'Unable to connect. Check your connection.');
    }
  }

  Future<void> csrf() => _refreshCsrf(internalAuthHandshake: false);

  Future<void> _refreshCsrf({required bool internalAuthHandshake}) async {
    final epoch = _epoch;
    final data = await _request(
      'csrf',
      internalAuthHandshake: internalAuthHandshake,
    );
    // A stale response cannot overwrite a different user's CSRF token.
    if (epoch != _epoch)
      throw const ApiException(409, 'Session changed.');
    _csrf = data['token'] as String;
  }

  Future<Account> signIn(String email, String password, {String? name}) =>
      _signIn(email, password, name: name);

  Future<Account> signInWithFactor(String email, String password, String code) =>
      _signIn(email, password, secondFactorCode: code);

  Future<Account> _signIn(String email, String password, {String? name, String? secondFactorCode}) async {
    // The next account begins a new epoch before any secure-storage await.
    final signInEpoch = _epoch + 1;
    _authTransitionEpoch = signInEpoch;
    _authTransitionOperation = 'login';
    _cookies.clear();
    _csrf = null;
    try {
      await forgetSession();
      if (signInEpoch != _epoch)
        throw const ApiException(409, 'Session changed.');
      await _refreshCsrf(internalAuthHandshake: true);
      if (signInEpoch != _epoch)
        throw const ApiException(409, 'Session changed.');
      final data = await _request(
        name == null ? 'login' : 'register',
        method: 'POST',
        body: {
          'email': email,
          'password': password,
          if (name != null) 'name': name,
          if (secondFactorCode != null) 'second_factor_code': secondFactorCode,
        },
        internalAuthHandshake: true,
      );
      if (signInEpoch != _epoch)
        throw const ApiException(409, 'Session changed.');
      await _refreshCsrf(internalAuthHandshake: true);
      if (signInEpoch != _epoch)
        throw const ApiException(409, 'Session changed.');
      return Account.fromJson(Map<String, dynamic>.from(data as Map));
    } catch (_) {
      // Login is a single credential transition, including the final CSRF
      // refresh. If any part fails, discard cookies received during the
      // partial handshake instead of leaving an authenticated UI session
      // behind a failed sign-in response. Never clear a newer identity.
      if (signInEpoch == _epoch &&
          _authTransitionEpoch == signInEpoch &&
          _authTransitionOperation == 'login') {
        _cookies.clear();
        _csrf = null;
      }
      rethrow;
    } finally {
      // A server rejection may have advanced the epoch during cleanup.
      // Release only this transition, never a newer concurrent transition.
      if (_authTransitionEpoch == signInEpoch &&
          _authTransitionOperation == 'login') {
        _authTransitionEpoch = null;
        _authTransitionOperation = null;
      }
    }
  }

  Future<void> signOut() async {
    // Allow only this identity's logout handshake during vault deletion.
    final logoutEpoch = _epoch + 1;
    _authTransitionEpoch = logoutEpoch;
    _authTransitionOperation = 'logout';
    try {
      await forgetSession();
      if (logoutEpoch != _epoch) return;
      await _request(
        'logout',
        method: 'POST',
        internalAuthHandshake: true,
      );
    } finally {
      // Even if platform deletion fails, don't retain active cookies.
      // Never wipe a newer login's cookie jar when superseded.
      if (logoutEpoch == _epoch) {
        _cookies.clear();
        _csrf = null;
      }
      if (_authTransitionEpoch == logoutEpoch &&
          _authTransitionOperation == 'logout') {
        _authTransitionEpoch = null;
        _authTransitionOperation = null;
      }
    }
  }

  Future<bool> setFavorite(int station, bool desired) async {
    final data = await request(
      'favorites/$station',
      method: desired ? 'PUT' : 'DELETE',
    );
    if (data is! Map || data['is_favorite'] is! bool)
      throw const ApiException(502, 'Unreadable preference response.');
    return data['is_favorite'] as bool;
  }

  Future<ApiPage<Station>> favorites({int page = 1}) async {
    final epoch = _epoch;
    var result = ApiPage<Station>.fromJson(
      await request('favorites', query: {'page': '$page'}),
      Station.fromJson,
    );
    if (epoch != _epoch) throw const ApiException(409, 'Session changed.');
    // A removal on another client may have removed the last page. Only GETs
    // are repeated, once, using the authoritative last-page number.
    if (result.items.isEmpty && result.current > result.last) {
      result = ApiPage<Station>.fromJson(
        await request('favorites', query: {'page': '${result.last}'}),
        Station.fromJson,
      );
    }
    if (epoch != _epoch) throw const ApiException(409, 'Session changed.');
    return result;
  }

  Future<ApiPage<Station>> catalog({
    CatalogFilter filter = const CatalogFilter(),
    int page = 1,
    bool includeFavorites = false,
  }) async {
    final epoch = _epoch;
    final data = await request(
      'stations',
      query: {...filter.query, 'page': '$page'},
    );
    var result = ApiPage<Station>.fromJson(data, Station.fromJson);
    if (includeFavorites && result.items.isNotEmpty) {
      if (epoch != _epoch) throw const ApiException(409, 'Session changed.');
      final query = <String, String>{};
      for (var i = 0; i < result.items.length; i++)
        query['station_ids[$i]'] = '${result.items[i].id}';
      final status = await request('favorites/status', query: query);
      if (epoch != _epoch) throw const ApiException(409, 'Session changed.');
      if (status is! Map ||
          status['favorite_station_ids'] is! List ||
          !(status['favorite_station_ids'] as List).every(
            (v) => v is int && v > 0,
          ))
        throw const ApiException(502, 'Unreadable preference response.');
      final saved = (status['favorite_station_ids'] as List).toSet();
      result = ApiPage(
        items: result.items
            .map((s) => Station.withFavorite(s, saved.contains(s.id)))
            .toList(),
        current: result.current,
        last: result.last,
        total: result.total,
      );
    }
    return result;
  }

  Future<List<Station>> stations() async {
    final data = await request('stations');
    return (data['data'] as List)
        .map((j) => Station.fromJson(Map<String, dynamic>.from(j as Map)))
        .toList();
  }

  void close() {
    _invalidateSessionGeneration();
    _remembered = false;
    _cookies.clear();
    _csrf = null;
    _sessionEvents.close();
    _http.close(force: true);
  }
}

class CatalogFilter {
  final String search;
  final String address;
  final String operatorName;
  final String access;
  final String maximumRate;
  final String recentSourceStatus;
  final String priceCurrency;
  final String connector;
  final String country;
  final int? minimumPower;
  final double? latitude, longitude, radiusKm;
  const CatalogFilter({
    this.search = '',
    this.address = '',
    this.operatorName = '',
    this.access = '',
    this.maximumRate = '',
    this.recentSourceStatus = '',
    this.priceCurrency = '',
    this.connector = '',
    this.country = '',
    this.minimumPower,
    this.latitude,
    this.longitude,
    this.radiusKm,
  });
  Map<String, String> get query => {
    if (search.trim().isNotEmpty) 'q': search.trim(),
    if (address.trim().isNotEmpty) 'address': address.trim(),
    if (operatorName.trim().isNotEmpty) 'operator': operatorName.trim(),
    if (access.trim().isNotEmpty) 'access': access.trim(),
    if (recentSourceStatus.isNotEmpty) 'recent_source_status':recentSourceStatus,
    if (maximumRate.trim().isNotEmpty) 'max_rate_per_kwh': maximumRate.trim(),
    if (priceCurrency.trim().isNotEmpty) 'price_currency': priceCurrency.trim().toUpperCase(),
    if (connector.isNotEmpty) 'connector_type': connector,
    if (country.trim().isNotEmpty) 'country': country.trim().toUpperCase(),
    if (minimumPower != null) 'min_power_kw': '$minimumPower',
    if (latitude != null) 'latitude': '$latitude',
    if (longitude != null) 'longitude': '$longitude',
    if (radiusKm != null) 'radius_km': '$radiusKm',
  };
}

class ApiPage<T> {
  final List<T> items;
  final int current;
  final int last;
  final int total;
  const ApiPage({
    required this.items,
    required this.current,
    required this.last,
    required this.total,
  });
  factory ApiPage.fromJson(
    dynamic data,
    T Function(Map<String, dynamic>) parse,
  ) {
    if (data is! Map ||
        data['data'] is! List ||
        data['current_page'] is! int ||
        data['last_page'] is! int ||
        data['total'] is! int) {
      throw const ApiException(502, 'Invalid pagination response.');
    }
    return ApiPage(
      items: (data['data'] as List)
          .map((row) => parse(Map<String, dynamic>.from(row as Map)))
          .toList(),
      current: data['current_page'] as int,
      last: data['last_page'] as int,
      total: data['total'] as int,
    );
  }
}
