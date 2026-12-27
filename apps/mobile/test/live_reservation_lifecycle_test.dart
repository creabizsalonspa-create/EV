import 'local_fixture_origin.dart';
import 'dart:convert';
import 'dart:io';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';

void main() {
  final path = Platform.environment['EV_NATIVE_ARRIVAL_FIXTURE'];
  test(
    'actual Laravel check-in is explicit, idempotent and scoped; unused expiry creates no session',
    () async {
      final f =
          jsonDecode(await File(path!).readAsString()) as Map<String, dynamic>;
      expect(f['fixture_only'], true);
      final api = EvApi(localFixtureOrigin());
      addTearDown(api.close);
      await api.signIn(f['customer'], f['password']);
      Future<void> assertNoSessionOrInvoice() async {
        for (final endpoint in ['simulations', 'finance/invoices']) {
          final page = await api.request(endpoint);
          expect(page['total'], 0, reason: endpoint);
          expect(page['data'], isEmpty, reason: endpoint);
        }
      }
      await assertNoSessionOrInvoice();
      Map<String, dynamic> reservationRow(
        Map<String, dynamic> page,
        Object? id,
      ) => (page['data'] as List).firstWhere((row) => row['id'] == id)
          as Map<String, dynamic>;
      final before = await api.request('reservations');
      final current = reservationRow(before, f['current']);
      expect(current['can_check_in'], true);
      final body = {'self_reported_arrival': true};
      final first = await api.request(
        'reservations/${f['current']}/check-in',
        method: 'POST',
        body: body,
      );
      expect(first['evidence'], 'SELF_REPORTED');
      expect(first['physical_presence_verified'], false);
      final retry = await api.request(
        'reservations/${f['current']}/check-in',
        method: 'POST',
        body: body,
      );
      expect(retry['replayed'], true);
      expect(
        retry['reservation']['checked_in_at'],
        first['reservation']['checked_in_at'],
      );
      final rows = await api.request('reservations');
      final receipt = reservationRow(rows, f['unused']);
      expect(receipt['status'], 'expired_unused');
      expect(DateTime.parse(receipt['expired_unused_at'] as String).isUtc, true);
      final legacy = reservationRow(rows, f['unused_legacy']);
      expect(legacy['status'], 'expired_unused');
      expect(legacy['expired_unused_at'], isNull);
      expect(legacy['reservation_terms_snapshot'], isNull);
      await expectLater(
        api.request(
          'reservations/${f['unused']}/check-in',
          method: 'POST',
          body: body,
        ),
        throwsA(isA<ApiException>().having((e) => e.status, 'status', 409)),
      );
      // Expiry and arrival are distinct from admission: neither creates
      // money or a session. A direct start on the expired booking also fails.
      await expectLater(
        api.request(
          'reservations/${f['unused']}/simulate-start',
          method: 'POST',
          body: {},
        ),
        throwsA(isA<ApiException>().having((e) => e.status, 'status', 409)),
      );
      await assertNoSessionOrInvoice();
      await api.signOut();
      await api.signIn(f['owner'], f['password']);
      final vendorRows = await api.request('reservations');
      final vendorReceipt = reservationRow(vendorRows, f['unused']);
      expect(vendorReceipt['expired_unused_at'], receipt['expired_unused_at']);
      expect(vendorReceipt['can_check_in'], false);
      expect(vendorReceipt['physical_presence_verified'], false);
      final vendorLegacy = reservationRow(vendorRows, f['unused_legacy']);
      expect(vendorLegacy['expired_unused_at'], isNull);
      expect(vendorLegacy['reservation_terms_snapshot'], isNull);
      await expectLater(
        api.request(
          'reservations/${f['current']}/check-in',
          method: 'POST',
          body: body,
        ),
        throwsA(isA<ApiException>().having((e) => e.status, 'status', 404)),
      );
    },
    skip: path == null
        ? 'Requires isolated actual Laravel fixture; run tests/native-reservation-lifecycle.cjs'
        : false,
  );
}
