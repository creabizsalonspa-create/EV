import 'dart:convert';
import 'dart:io';
import 'package:creabiz_ev/api.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  final fixture = Platform.environment['EV_NATIVE_PRIVACY_FIXTURE'];
  test(
    'native rights requests use canonical private receipts and reject other accounts',
    () async {
      final f =
          jsonDecode(await File(fixture!).readAsString())
              as Map<String, dynamic>;
      expect(f['fixture_only'], true);
      final api = EvApi(Uri.parse(f['base'] as String));
      addTearDown(api.close);
      final customer = f['accounts']['customer'];
      final other = f['accounts']['other'];
      await api.signIn(
        customer['email'] as String,
        customer['password'] as String,
      );
      final body = <String, dynamic>{
        'kind': 'access',
        'details': 'Please review access to my retained personal information.',
        'idempotency_key': 'native-privacy-${f['run']}',
      };
      final receipt = await api.request(
        'account/privacy-requests',
        method: 'POST',
        body: body,
      );
      expect(receipt['automated_erasure_performed'], false);
      final repeated = await api.request(
        'account/privacy-requests',
        method: 'POST',
        body: body,
      );
      expect(repeated['id'], receipt['id']);
      final mine = await api.request('account/privacy-requests');
      expect(mine['data'], hasLength(1));
      expect(mine['data'][0]['details'], body['details']);
      expect(mine['data'][0].containsKey('review_note'), false);
      await api.signOut();
      await api.signIn(other['email'] as String, other['password'] as String);
      expect((await api.request('account/privacy-requests'))['data'], isEmpty);
      await expectLater(
        api.request(
          'account/privacy-requests/${receipt['id']}/withdraw',
          method: 'POST',
        ),
        throwsA(isA<ApiException>().having((e) => e.status, 'status', 404)),
      );
      await api.signOut();
      await api.signIn(
        customer['email'] as String,
        customer['password'] as String,
      );
      final withdrawn = await api.request(
        'account/privacy-requests/${receipt['id']}/withdraw',
        method: 'POST',
      );
      expect(withdrawn['status'], 'withdrawn');
      final closedRetry = await api.request(
        'account/privacy-requests',
        method: 'POST',
        body: body,
      );
      expect(closedRetry['id'], receipt['id']);
      expect(closedRetry['status'], 'withdrawn');
      expect(
        (await api.request('account/privacy-requests'))['data'],
        hasLength(1),
      );
    },
    skip: fixture == null
        ? 'Requires explicit private local Laravel privacy fixture; no automated erasure.'
        : false,
  );
  test(
    'native private copy reads authenticated source and discard prevents subsequent access',
    () async {
      final f =
          jsonDecode(await File(fixture!).readAsString())
              as Map<String, dynamic>;
      expect(f['fixture_only'], true);
      final base = Uri.parse(f['base'] as String);
      expect(base.host, '127.0.0.1');
      expect(base.scheme, 'http');
      final api = EvApi(base);
      addTearDown(api.close);
      final owner = f['accounts']['copycustomer'];
      final account = await api.signIn(owner['email'], owner['password']);
      final requestId = f['copy_request_id'] as int;
      expect(account.id, owner['id']);
      final path = 'account/privacy-requests/$requestId/access-copy';
      final copy = await api.request(
        path,
        method: 'POST',
        body: {'password': owner['password']},
      );
      expect(copy['owner_id'], allOf(isA<int>(), account.id));
      expect(copy['request_id'], allOf(isA<int>(), requestId));
      expect(copy['schema_version'], 1);
      expect(copy['sections']['profile']['email'], owner['email']);
      expect(copy['sections']['profile'].containsKey('password'), false);
      final discard = await api.request('$path/revoke', method: 'POST');
      expect(discard['request_id'], allOf(isA<int>(), requestId));
      expect(discard['discarded'], isTrue);
      await expectLater(
        api.request(
          path,
          method: 'POST',
          body: {'password': owner['password']},
        ),
        throwsA(isA<ApiException>().having((e) => e.status, 'status', 410)),
      );
    },
    skip: fixture == null ? 'Requires owned local privacy-copy fixture' : false,
  );
}
