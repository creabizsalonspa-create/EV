import 'dart:convert';
import 'dart:io';

import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/charger_logs.dart';
import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  final fixturePath = Platform.environment['EV_REGISTERED_DIAGNOSTIC_FIXTURE'];
  test(
    'registered TLS diagnostic files are private on both OCPP protocols',
    () async {
      final fixture =
          jsonDecode(await File(fixturePath!).readAsString())
              as Map<String, dynamic>;
      expect(fixture['fixture_only'], isTrue);
      expect(fixture['base'], 'http://127.0.0.1:8001');
      final chargers = (fixture['chargers'] as List)
          .cast<Map<String, dynamic>>();
      expect(
        chargers.map((charger) => charger['protocol']),
        unorderedEquals(['1.6', '2.0.1']),
      );
      final api = EvApi(Uri.parse(fixture['base'] as String));
      addTearDown(api.close);
      final company = fixture['company_id'];
      final password = fixture['password'] as String;
      String historyPath(Map<String, dynamic> charger) =>
          'vendor-ops/companies/$company/chargers/${charger['id']}/diagnostic-logs';
      String downloadPath(Map<String, dynamic> charger) =>
          '${historyPath(charger)}/${charger['operation_id']}/download';

      await api.signIn(fixture['owner'] as String, password);
      for (final charger in chargers) {
        final page = parseDiagnosticLogPage(
          await api.request(historyPath(charger)),
        );
        expect(page['evidence'], 'AUTHENTICATED_SOURCE');
        final row = (page['data'] as List).singleWhere(
          (value) => value['id'] == charger['operation_id'],
        );
        expect(row['evidence'], 'AUTHENTICATED_SOURCE');
        expect(row['physical_device_verified'], isFalse);
        expect(row['can_download'], isTrue);
        expect(row['protocol'], charger['protocol']);
        expect(row['file_size'], charger['file_size']);
        expect(row['file_sha256'], charger['file_digest']);
        final file = await api.downloadDiagnosticLog(downloadPath(charger));
        expect(file.mime, 'application/octet-stream');
        expect(file.bytes.length, charger['file_size']);
        expect(sha256.convert(file.bytes).toString(), charger['file_digest']);
      }

      await api.signOut();
      await api.signIn(fixture['customer'] as String, password);
      final private = throwsA(
        isA<ApiException>().having((error) => error.status, 'status', 404),
      );
      for (final charger in chargers) {
        await expectLater(api.request(historyPath(charger)), private);
        await expectLater(
          api.downloadDiagnosticLog(downloadPath(charger)),
          private,
        );
      }
    },
    skip: fixturePath == null
        ? 'Requires the isolated registered TLS diagnostic fixture.'
        : false,
  );
}
