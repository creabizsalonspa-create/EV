import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:creabiz_ev/api.dart';
import 'package:creabiz_ev/charger_firmware.dart';
import 'test_support.dart';

class FirmwareApi extends FixtureApi {
  bool manager = true,
      fail = true,
      revoked = false,
      policy = false;
  final attempts = <Map<String, dynamic>>[];
  final operationRows = <Map<String, dynamic>>[];
  final operationActions = <(String, Map<String, dynamic>)>[];
  final operationPageReads = <String?>[];
  int? operationReplyPage, releaseReplyPage;
  int operationLastPage = 1;
  String releaseModel = 'Fixture';
  String? releaseRevokedAt;
  bool active = true;
  bool failCompatibility = false;
  bool invalidCompatibility = false;
  bool signerUntrusted = false;
  bool listUnavailable = false;
  Completer<void>? delayedCompatibility;
  int compatibilityReads = 0;
  @override
  bool Function() sessionFence() =>
      () => active;
  @override
  Future<dynamic> request(
    String path, {
    String method = 'GET',
    Map<String, dynamic>? body,
    Map<String, String> query = const {},
  }) async {
    if (path.contains('/firmware-operations/')) {
      expect(method, 'POST');
      operationActions.add((path, Map<String, dynamic>.from(body!)));
      return {'source_command_sent': false};
    }
    if (path.endsWith('/firmware-compatibility')) {
      expect(method, 'GET');
      compatibilityReads++;
      if (delayedCompatibility != null) await delayedCompatibility!.future;
      if (failCompatibility) {
        throw const ApiException(503, 'PRIVATE SOURCE SECRET');
      }
      return {
        'charger_id': 2,
        'manufacturer': 'Synthetic',
        'model': 'Fixture',
        'protocol': '1.6',
        'observed_source_firmware': 'sim-fw-v1',
        'source_last_message_at': '2026-11-23T02:00:00Z',
        'source_freshness_seconds': 300,
        'source_snapshot_verified': !invalidCompatibility,
        'physical_hardware_accepted': false,
        'firmware_dispatch_authorized': false,
        'releases': [
          {
            'release_id': 1,
            'version': 'sim-v1',
            'signed_compatibility_policy': true,
            'signer_currently_trusted': !signerUntrusted,
            'revoked': false,
            'matches_observed_source': true,
          },
        ],
      };
    }
    if (path.endsWith('/firmware-releases')) {
      expect(method, 'GET');
      expect(query['manufacturer'], 'Synthetic');
      expect(query['model'], 'Fixture');
      expect(query['active'], 'true');
      return {
        'data': revoked
            ? <Map<String, dynamic>>[]
            : [
                {
                  'id': 1,
                  'version': 'sim-v1',
                  'sha256': 'synthetic',
                  'manufacturer': 'Synthetic',
                  'model': releaseModel,
                  'revoked_at': releaseRevokedAt,
                  if (policy)
                    'compatibility_policy': {
                      'protocols': ['1.6'],
                      'from_versions': ['sim-fw-v1'],
                      'manifest_sha256': 'synthetic-hash',
                    },
                },
              ],
        'current_page': releaseReplyPage ?? 1,
        'last_page': releaseReplyPage ?? 1,
        'total': revoked ? 0 : 1,
      };
    }
    expect(path, 'vendor-ops/companies/1/chargers/2/firmware-operations');
    if (method == 'GET' && listUnavailable) {
      throw const ApiException(503, 'PRIVATE OLD ACCOUNT SOURCE');
    }
    if (method == 'POST') {
      attempts.add(Map<String, dynamic>.from(body!));
      if (fail) throw const ApiException(503, 'PRIVATE SOURCE URL');
      return {'id': 7, 'status': 'outcome_unknown'};
    }
    operationPageReads.add(query['page']);
    return {
      'data': operationRows,
      'current_page': operationReplyPage ?? int.parse(query['page']!),
      'last_page': operationLastPage,
      'total': operationRows.length,
      'can_manage': manager,
      'adapter_enabled': true,
      'physical_execution_verified': false,
    };
  }
}

void main() {
  testWidgets('firmware actions follow recorded operation eligibility', (
    tester,
  ) async {
    await tester.binding.setSurfaceSize(const Size(800, 3500));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    const attempted = '2026-12-28T00:00:00Z';
    const cancel = 'Cancel firmware before dispatch';
    const review = 'Review firmware source evidence';
    const missing = Object();
    const cases = <(String, Object?, Object?, Object?, String?)>[
      ('requested', true, null, null, cancel),
      ('not_dispatched', true, attempted, null, cancel),
      ('transport_submitted', false, attempted, null, review),
      ('outcome_unknown', false, attempted, null, review),
      ('dispatching', false, attempted, null, review),
      ('requested', false, null, null, null),
      ('requested', null, null, null, null),
      ('requested', true, attempted, null, null),
      ('not_dispatched', false, attempted, null, null),
      ('transport_submitted', true, attempted, null, null),
      ('outcome_unknown', false, null, null, null),
      ('dispatching', false, '', null, null),
      ('dispatching', false, ' \t ', null, null),
      ('dispatching', false, 123, null, null),
      ('transport_submitted', false, attempted, attempted, null),
      ('requested', true, null, missing, null),
      ('requested', true, null, false, null),
      ('transport_submitted', false, attempted, missing, null),
      ('source_failed', false, attempted, null, null),
      ('cancelled_unsent', false, null, null, null),
      ('future_status', false, attempted, null, null),
      ('not_dispatched', true, attempted, null, null),
    ];
    final api = FirmwareApi();
    for (final (index, row) in cases.indexed) {
      final (status, canCancel, attemptedAt, reviewedAt, expected) = row;
      api.operationRows.add({
        'id': index + 1,
        'version': 'sim-v1',
        'sha256': 'synthetic',
        'status': status,
        if (canCancel != null) 'can_cancel': canCancel,
        'attempted_at': attemptedAt,
        if (status == 'not_dispatched' && expected == cancel)
          'pre_dispatch_blocked_at': attempted,
        if (reviewedAt != missing) 'reviewed_at': reviewedAt,
        'created_at': attempted,
      });
    }
    await tester.pumpWidget(
      MaterialApp(
        home: ChargerFirmwareView(
          api: api,
          companyId: 1,
          chargerId: 2,
          manufacturer: 'Synthetic',
          model: 'Fixture',
          onExpired: () {},
        ),
      ),
    );
    await tester.pumpAndSettle();

    Finder card(int id) => find.ancestor(
      of: find.text('#$id · sim-v1'),
      matching: find.byType(Card),
    );
    Finder label(int id, String text) =>
        find.descendant(of: card(id), matching: find.text(text));

    for (final (index, row) in cases.indexed) {
      final (_, _, _, _, expected) = row;
      final id = index + 1;
      expect(card(id), findsOneWidget);
      for (final action in [cancel, review]) {
        expect(
          label(id, action),
          action == expected ? findsOneWidget : findsNothing,
        );
      }
    }
    expect(api.operationActions, isEmpty);

    const note = 'Confirmed synthetic maintenance record';
    for (final (id, title) in [(2, cancel), (3, review)]) {
      await tester.tap(label(id, title));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextFormField), note);
      await tester.tap(find.text('Confirm'));
      await tester.pumpAndSettle();
    }
    const path = 'vendor-ops/companies/1/chargers/2/firmware-operations';
    expect(api.operationActions.map((action) => action.$1), [
      '$path/2/cancel',
      '$path/3/review',
    ]);
    for (final (_, body) in api.operationActions) {
      expect(body, {'note': note});
    }
    expect(api.attempts, isEmpty);

    final retiredCancel = tester.widget<TextButton>(find.ancestor(
      of: label(2, cancel),
      matching: find.byType(TextButton),
    )).onPressed!;
    api.operationRows[1]['reviewed_at'] = attempted;
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(label(2, cancel), findsNothing);
    retiredCancel();
    await tester.pumpAndSettle();
    expect(find.byType(TextFormField), findsNothing);
    expect(api.operationActions, hasLength(2));

    api.manager = false;
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(card(2), findsOneWidget);
    expect(card(3), findsOneWidget);
    expect(find.text(cancel), findsNothing);
    expect(find.text(review), findsNothing);
    expect(api.operationActions, hasLength(2));
  });

  testWidgets('firmware pages validate the request and release scope', (
    tester,
  ) async {
    await tester.binding.setSurfaceSize(const Size(800, 900));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    const cancel = 'Cancel firmware before dispatch';
    const request = 'Request signed firmware';
    const row = {
      'id': 7,
      'version': 'sim-op',
      'sha256': 'synthetic',
      'status': 'requested',
      'attempted_at': null,
      'reviewed_at': null,
      'can_cancel': true,
    };
    final api = FirmwareApi()
      ..operationLastPage = 2
      ..operationRows.add(row);
    await tester.pumpWidget(
      MaterialApp(
        home: ChargerFirmwareView(
          api: api,
          companyId: 1,
          chargerId: 2,
          manufacturer: 'Synthetic',
          model: 'Fixture',
          onExpired: () {},
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text(cancel), findsOneWidget);
    expect(find.text(request), findsOneWidget);

    Future<void> tap(String title) async {
      await tester.tap(find.text(title));
      await tester.pumpAndSettle();
    }

    api.operationReplyPage = 1;
    await tap('Next');
    expect(find.text('#7 · sim-op'), findsNothing);
    expect(find.text(cancel), findsNothing);
    expect(find.text(request), findsNothing);
    api.operationReplyPage = null;
    await tap('Refresh');
    expect(api.operationPageReads, ['1', '2', '2']);
    expect(find.text(cancel), findsOneWidget);
    expect(find.text(request), findsOneWidget);

    api.operationRows.add(row);
    await tap('Refresh');
    expect(find.text('#7 · sim-op'), findsNothing);
    expect(find.text(cancel), findsNothing);
    expect(find.text(request), findsNothing);
    api.operationRows.removeLast();

    for (final (replyPage, model, revokedAt) in [
      (2, 'Fixture', null),
      (1, 'Other model', null),
      (1, 'Fixture', '2026-12-28T00:00:00Z'),
    ]) {
      api
        ..releaseReplyPage = replyPage
        ..releaseModel = model
        ..releaseRevokedAt = revokedAt;
      await tap('Refresh');
      expect(find.text(cancel), findsOneWidget);
      expect(find.text(request), findsNothing);
    }
    api.releaseRevokedAt = null;
    await tap('Refresh');
    expect(find.text(cancel), findsOneWidget);
    expect(find.text(request), findsOneWidget);
    expect(api.operationActions, isEmpty);
    expect(api.attempts, isEmpty);
  });

  testWidgets(
    'unknown firmware response keeps exact release and identity even after catalog revocation',
    (tester) async {
      final api = FirmwareApi();
      await tester.pumpWidget(
        MaterialApp(
          home: ChargerFirmwareView(
            api: api,
            companyId: 1,
            chargerId: 2,
            manufacturer: 'Synthetic',
            model: 'Fixture',
            onExpired: () {},
          ),
        ),
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(find.text('Request signed firmware'));
      await tester.tap(find.text('Request signed firmware'));
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byType(TextFormField),
        'Approved signed simulator image only',
      );
      await tester.tap(find.text('Confirm'));
      await tester.pumpAndSettle();
      expect(api.attempts, hasLength(1));
      expect(find.textContaining('PRIVATE SOURCE URL'), findsNothing);
      await tester.pump(const Duration(seconds: 10));
      expect(api.attempts, hasLength(1));
      api.revoked = true;
      await tester.ensureVisible(find.text('Refresh'));
      await tester.tap(find.text('Refresh'));
      await tester.pumpAndSettle();
      api.fail = false;
      await tester.ensureVisible(find.text('Retry saved request'));
      await tester.tap(find.text('Retry saved request'));
      await tester.pumpAndSettle();
      expect(api.attempts, hasLength(2));
      expect(api.attempts[0], api.attempts[1]);
      expect(api.attempts[0]['release_id'], 1);
    },
  );
  testWidgets('explicit source firmware matrix read is private and never sends commands', (tester) async {
    final api = FirmwareApi()..policy = true;
    await tester.pumpWidget(MaterialApp(
      home: ChargerFirmwareView(
        api: api,
        companyId: 1,
        chargerId: 2,
        manufacturer: 'Synthetic',
        model: 'Fixture',
        onExpired: () {},
      ),
    ));
    await tester.pumpAndSettle();
    expect(api.compatibilityReads, 0, reason: 'Source reads require explicit action.');
    final button = find.text('Check live source firmware compatibility');
    await tester.ensureVisible(button);
    await tester.tap(button);
    await tester.pumpAndSettle();
    expect(api.compatibilityReads, 1);
    expect(find.text('Authenticated source snapshot'), findsOneWidget);
    expect(find.textContaining('sim-fw-v1'), findsWidgets);
    expect(find.textContaining('Signed source match'), findsOneWidget);
    expect(find.textContaining('physical installation'), findsWidgets);
    expect(api.attempts, isEmpty);

    api.failCompatibility = true;
    await tester.ensureVisible(button);
    await tester.tap(button);
    await tester.pumpAndSettle();
    expect(find.text('Authenticated source snapshot'), findsNothing);
    expect(find.textContaining('could not be verified'), findsOneWidget);
    expect(find.textContaining('PRIVATE SOURCE SECRET'), findsNothing);
    expect(api.attempts, isEmpty);

    api.failCompatibility = false;
    api.signerUntrusted = true;
    await tester.ensureVisible(button);
    await tester.tap(button);
    await tester.pumpAndSettle();
    expect(find.textContaining('Signed source match'), findsNothing);
    expect(find.textContaining('Not verified for this source'), findsOneWidget);
    expect(api.attempts, isEmpty);

    api.signerUntrusted = false;
    api.invalidCompatibility = true;
    await tester.ensureVisible(button);
    await tester.tap(button);
    await tester.pumpAndSettle();
    expect(find.text('Authenticated source snapshot'), findsNothing);
    expect(find.textContaining('could not be verified'), findsOneWidget);
    expect(api.attempts, isEmpty);
  });

  testWidgets('an unfinished source-matrix read fences all firmware maintenance actions', (tester) async {
    final api = FirmwareApi()..delayedCompatibility = Completer<void>();
    await tester.pumpWidget(MaterialApp(
      home: ChargerFirmwareView(
        api: api,
        companyId: 1,
        chargerId: 2,
        manufacturer: 'Synthetic',
        model: 'Fixture',
        onExpired: () {},
      ),
    ));
    await tester.pumpAndSettle();
    final inspection = find.text('Check live source firmware compatibility');
    await tester.ensureVisible(inspection);
    await tester.tap(inspection);
    await tester.pump();
    expect(api.compatibilityReads, 1);
    final submit = find.ancestor(
      of: find.text('Request signed firmware'),
      matching: find.byType(FilledButton),
    );
    expect(tester.widget<FilledButton>(submit).onPressed, isNull);
    expect(api.attempts, isEmpty);
    api.delayedCompatibility!.complete();
    await tester.pumpAndSettle();
    expect(find.text('Authenticated source snapshot'), findsOneWidget);
    expect(api.attempts, isEmpty);
  });

  testWidgets('failed firmware list refresh clears old operation grants and never leaks the source', (tester) async {
    final api = FirmwareApi();
    await tester.pumpWidget(MaterialApp(
      home: ChargerFirmwareView(
        api: api,
        companyId: 1,
        chargerId: 2,
        manufacturer: 'Synthetic',
        model: 'Fixture',
        onExpired: () {},
      ),
    ));
    await tester.pumpAndSettle();
    expect(find.text('Request signed firmware'), findsOneWidget);
    expect(find.text('Check live source firmware compatibility'), findsOneWidget);
    api.listUnavailable = true;
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(find.text('Request signed firmware'), findsNothing);
    expect(find.text('Check live source firmware compatibility'), findsNothing);
    expect(find.textContaining('PRIVATE OLD ACCOUNT SOURCE'), findsNothing);
    expect(api.attempts, isEmpty);
    api.listUnavailable = false;
    await tester.tap(find.text('Refresh'));
    await tester.pumpAndSettle();
    expect(find.text('Request signed firmware'), findsOneWidget);
    expect(find.text('Check live source firmware compatibility'), findsOneWidget);
    expect(api.attempts, isEmpty);
  });

  testWidgets('read-only inventory has no firmware deployment action', (
    tester,
  ) async {
    final api = FirmwareApi()..manager = false;
    await tester.pumpWidget(
      MaterialApp(
        home: ChargerFirmwareView(
          api: api,
          companyId: 1,
          chargerId: 2,
          manufacturer: 'Synthetic',
          model: 'Fixture',
          onExpired: () {},
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('Request signed firmware'), findsNothing);
    expect(api.attempts, isEmpty);
  });
}
