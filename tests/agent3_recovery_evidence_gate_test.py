"""Agent 3 strict same-run recovery-evidence negative tests."""
import importlib.util
import json
from pathlib import Path
import tempfile
import unittest
from unittest.mock import patch

ROOT = Path(__file__).resolve().parents[1]
spec = importlib.util.spec_from_file_location('recover_gate',
    ROOT / 'scripts/recovery-evidence-gate.py')
gate = importlib.util.module_from_spec(spec)
spec.loader.exec_module(gate)
SHA = 'c'*40
PROVENANCE = {'source_sha': SHA, 'workflow_run_id': '1234567',
              'workflow_run_attempt': '1'}

def evidence():
    business = {
        **PROVENANCE, 'status': 'PASS',
        'classification': 'disposable staging software only',
        'dump_sha256': 'a'*64,
        'synthetic_private_archive_sha256': 'b'*64,
        'migration_history_md5': 'c'*32,
        'synthetic_data_md5': 'd'*32,
        'laravel_migration_rows': 23,
        'restored_http_catalog': '200 and synthetic non-controllable records',
        'canonical_domain_restored': True,
        'unpaid_simulated_financial_records_restored': True,
        'authenticated_backup_encryption_roundtrip': True,
        'wrong_backup_decryption_key_rejected': True,
        'all_public_tables_and_sequences_match': True,
        'canonical_domain_fingerprint': {'table_count': 250, 'row_count': 310, 'sequence_count': 150, 'fingerprint_sha256': 'a'*64},
        'external_acceptance': 'not tested',
        'laravel_encrypted_record_restored': True,
        'wrong_laravel_key_rejected': True,
        'synthetic_private_file_restored': True,
        'post_snapshot_write_excluded': True,
        'post_snapshot_private_write_excluded': True,
        'archive_tamper_rejected': True,
        'run_local_manifest_hmac_verified': True,
        'single_transaction_restore': True,
        'isolated_runtime_verified': True,
        'distinct_cluster_system_ids_verified': True,
        'restore_target_previously_empty': True,
        'drill_started_epoch': 1790000000,
        'snapshot_started_epoch': 1790000010,
        'snapshot_completed_epoch': 1790000020,
        'restore_started_epoch': 1790000030,
        'drill_completed_epoch': 1790000040,
        'private_archive_tamper_rejected': True,
        'concatenated_private_archive_rejected': True,
        'queue_worker_started': True,
        'durable_queue_job_restored_and_executed': True,
        'database_session_cache_restored': True,
        'post_snapshot_session_cache_changes_excluded': True,
        'post_snapshot_queue_write_excluded': True,
        'scheduler_bootstrapped': True,
    }
    csms = {
        **PROVENANCE, 'status': 'PASS',
        'classification': 'disposable synthetic PostGIS recovery, not CitrineOS acceptance',
        'database_archive_sha256': 'e'*64,
        'encrypted_archive_sha256': 'c'*64,
        'authenticated_decrypted_archive_restored': True,
        'wrong_encryption_key_rejected': True,
        'synthetic_geospatial_data_md5': 'f'*32,
        'recovered_rows': 2,
        'srid': 4326,
        'post_snapshot_write_excluded': True,
        'real_citrineos_schema_restored': False,
        'rabbitmq_broker_restored': False,
        'physical_charger_or_money': False,
        'archive_tamper_rejected': True,
        'run_local_manifest_hmac_verified': True,
        'single_transaction_restore': True,
        'isolated_runtime_verified': True,
        'distinct_cluster_system_ids_verified': True,
        'restore_target_previously_empty': True,
        'drill_started_epoch': 1790000000,
        'snapshot_started_epoch': 1790000010,
        'snapshot_completed_epoch': 1790000020,
        'restore_started_epoch': 1790000030,
        'drill_completed_epoch': 1790000040,
    }
    return business, csms

class GateTest(unittest.TestCase):
    def test_second_tar_rejection_requires_explicit_boolean_proof(self):
        for value in (None, False, 1, 'true'):
            with self.subTest(value=value):
                business, csms = evidence()
                key = 'concatenated_private_archive_rejected'
                if value is None:
                    del business[key]
                else:
                    business[key] = value
                with self.assertRaises(gate.EvidenceError):
                    gate.inspect_proofs(business, csms, SHA, '1234567', '1')

    def test_each_independent_archive_needs_a_distinct_digest(self):
        from itertools import combinations
        fields = [(0, 'dump_sha256'), (0, 'synthetic_private_archive_sha256'),
                  (1, 'database_archive_sha256'), (1, 'encrypted_archive_sha256')]
        for (i, source), (j, target) in combinations(fields, 2):
            with self.subTest(source=source, target=target):
                records = evidence()
                records[j][target] = records[i][source]
                with self.assertRaises(gate.EvidenceError):
                    gate.inspect_proofs(*records, SHA, '1234567', '1')

    def test_missing_partial_or_malformed_canonical_domain_proof_rejected(self):
        import copy
        original, csms = evidence()
        cases = [
            ('canonical_domain_restored', False),
            ('unpaid_simulated_financial_records_restored', False),
            ('authenticated_backup_encryption_roundtrip', False),
            ('wrong_backup_decryption_key_rejected', False),
            ('all_public_tables_and_sequences_match', False),
            ('canonical_domain_fingerprint', {}),
            ('canonical_domain_fingerprint', {'table_count':True, 'row_count':1, 'sequence_count':1, 'fingerprint_sha256':'a'*64}),
            ('canonical_domain_fingerprint', {'table_count':250, 'row_count':1, 'sequence_count':1, 'fingerprint_sha256':'not-a-digest'}),
        ]
        for field, value in cases:
            with self.subTest(field=field, value=value):
                business = copy.deepcopy(original)
                business[field] = value
                with self.assertRaises(gate.EvidenceError):
                    gate.inspect_proofs(business, csms, SHA, '1234567', '1')

    def test_success_is_never_production_acceptance(self):
        result=gate.inspect_proofs(*evidence(),SHA,'1234567','1')
        self.assertEqual(result['status'],'PASS')
        self.assertFalse(result['production_ready'])
        self.assertFalse(result['cross_service_consistent_snapshot_proven'])
        self.assertFalse(result['production_rpo_rto_proven'])
        self.assertEqual(result['business_synthetic_snapshot_age_seconds'], 30)
        self.assertEqual(result['business_synthetic_restore_duration_seconds'], 10)
        self.assertEqual(result['csms_synthetic_drill_duration_seconds'], 40)

    def test_recovery_timing_rejects_missing_reordered_or_implausible_clock_data(self):
        for selected in ('business', 'csms'):
            for bad in (None, True, '1790000030', -1, 1500000000, 4102444801):
                with self.subTest(selected=selected, value=bad):
                    b,c=evidence()
                    obj=b if selected=='business' else c
                    obj['restore_started_epoch']=bad
                    with self.assertRaises(gate.EvidenceError):
                        gate.inspect_proofs(b,c,SHA,'1234567','1')
            for values in (
                {'snapshot_started_epoch': 1790000050},
                {'snapshot_completed_epoch': 1790000001},
                {'drill_completed_epoch': 1790090000},
            ):
                with self.subTest(selected=selected, values=values):
                    b,c=evidence()
                    (b if selected=='business' else c).update(values)
                    with self.assertRaises(gate.EvidenceError):
                        gate.inspect_proofs(b,c,SHA,'1234567','1')

    def test_business_negative_states(self):
        cases=[
            ('status','FAIL'),('source_sha','f'*40),
            ('workflow_run_id','1234568'),('workflow_run_attempt','2'),
            ('dump_sha256','invalid'),('synthetic_private_archive_sha256',None),
            ('migration_history_md5','wrong'),('laravel_migration_rows',True),
            ('laravel_migration_rows',0),('laravel_encrypted_record_restored',False),
            ('wrong_laravel_key_rejected',False),
            ('synthetic_private_file_restored',False),
            ('post_snapshot_write_excluded',False),
            ('post_snapshot_private_write_excluded',False),
            ('archive_tamper_rejected',False),
            ('run_local_manifest_hmac_verified',False),
            ('single_transaction_restore',False),
            ('isolated_runtime_verified',False),
            ('distinct_cluster_system_ids_verified',False),
            ('restore_target_previously_empty',False),
            ('private_archive_tamper_rejected',False),
            ('queue_worker_started',False),
            ('durable_queue_job_restored_and_executed',False),
            ('database_session_cache_restored',False),
            ('post_snapshot_session_cache_changes_excluded',False),
            ('post_snapshot_queue_write_excluded',False),
            ('scheduler_bootstrapped',False),('external_acceptance','yes'),
        ]
        for field,value in cases:
            with self.subTest(field=field,value=value):
                b,c=evidence()
                b[field]=value
                with self.assertRaises(gate.EvidenceError):
                    gate.inspect_proofs(b,c,SHA,'1234567','1')

    def test_csms_negative_states(self):
        cases=[
            ('status','PENDING'),('source_sha','f'*40),
            ('workflow_run_id','99'),('workflow_run_attempt','3'),
            ('database_archive_sha256','invalid'),
            ('encrypted_archive_sha256','invalid'),('encrypted_archive_sha256','e'*64),
            ('authenticated_decrypted_archive_restored',False),('wrong_encryption_key_rejected',False),
            ('synthetic_geospatial_data_md5','wrong'),
            ('recovered_rows',True),('recovered_rows',3),('srid',0),
            ('post_snapshot_write_excluded',False),
            ('real_citrineos_schema_restored',True),('rabbitmq_broker_restored',True),
            ('physical_charger_or_money',True),
            ('archive_tamper_rejected',False),
            ('run_local_manifest_hmac_verified',False),
            ('single_transaction_restore',False),
            ('isolated_runtime_verified',False),
            ('distinct_cluster_system_ids_verified',False),
            ('restore_target_previously_empty',False),
        ]
        for field,value in cases:
            with self.subTest(field=field,value=value):
                b,c=evidence()
                c[field]=value
                with self.assertRaises(gate.EvidenceError):
                    gate.inspect_proofs(b,c,SHA,'1234567','1')

    def test_recovery_proof_rejects_duplicate_nested_keys_and_nonfinite_values(self):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d)/'proof.json'
            for payload in (
                '{"status":"PASS","status":"FAIL"}',
                '{"data":{"source_sha":"good","source_sha":"bad"}}',
                '{"value":NaN}',
                '{"value":Infinity}',
                '{"value":-Infinity}',
                '{"value":1e999}',
                '{"nested":{"value":-1e999}}',
            ):
                with self.subTest(payload=payload):
                    path.write_text(payload)
                    with self.assertRaises(gate.EvidenceError):
                        gate.read_proof(path)
            path.write_text('{"status":"PASS","metadata":{"numbers":[1,2,3]}}')
            self.assertEqual(gate.read_proof(path)['status'], 'PASS')

    def test_unexpected_domain_fields_cannot_reach_retained_summary(self):
        b, c = evidence()
        b['canonical_domain_fingerprint']['unexpected_private_field'] = 'synthetic sentinel'
        with self.assertRaises(gate.EvidenceError):
            gate.inspect_proofs(b, c, SHA, '1234567', '1')

    def test_deeply_nested_evidence_is_rejected_without_parser_traceback(self):
        with tempfile.TemporaryDirectory() as d:
            path = Path(d)/'proof.json'
            path.write_text('{"nested":' + '[' * 2000 + '0' + ']' * 2000 + '}')
            with self.assertRaises(gate.EvidenceError):
                gate.read_proof(path)

    def test_nesting_limit_ignores_escaped_string_content(self):
        value = {'quoted': '[{' * 100 + '"\\' + ']}' * 100}
        self.assertEqual(gate.read_strict_json(json.dumps(value).encode()), value)
        self.assertIsInstance(gate.read_strict_json(
            ('{"v":' + '[' * 31 + '0' + ']' * 31 + '}').encode()), dict)
        with self.assertRaises(gate.EvidenceError):
            gate.read_strict_json(
                ('{"v":' + '[' * 32 + '0' + ']' * 32 + '}').encode())

    def test_named_pipe_evidence_is_rejected_without_waiting_for_a_writer(self):
        import os
        if not hasattr(os, 'mkfifo'):
            self.skipTest('FIFO creation requires POSIX')
        with tempfile.TemporaryDirectory() as d:
            pipe = Path(d)/'fake-proof.json'
            os.mkfifo(pipe, 0o600)
            with self.assertRaises(gate.EvidenceError):
                gate.read_proof(pipe)

    def test_bounded_json_and_symlink_rejected(self):
        with tempfile.TemporaryDirectory() as d:
            file=Path(d)/'proof.json'
            file.write_text('not-json')
            with self.assertRaises(gate.EvidenceError):
                gate.read_proof(file)
            link=Path(d)/'link.json'
            link.symlink_to(file)
            with self.assertRaises(gate.EvidenceError):
                gate.read_proof(link)

    def test_symlink_substituted_at_open_is_rejected(self):
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            candidate = root / 'proof.json'
            original = root / 'original.json'
            candidate.write_text('{"status":"PASS"}')
            real_open = gate.os.open
            swapped = False

            def swap_before_open(path, flags, *args, **kwargs):
                nonlocal swapped
                if str(path) == str(candidate) and not swapped:
                    candidate.rename(original)
                    candidate.symlink_to(original)
                    swapped = True
                return real_open(path, flags, *args, **kwargs)

            with patch.object(gate.os, 'open', side_effect=swap_before_open):
                with self.assertRaises(gate.EvidenceError):
                    gate.read_proof(candidate)
            self.assertTrue(swapped)

    def test_recovery_proof_rejects_hardlinks(self):
        import os
        with tempfile.TemporaryDirectory() as d:
            proof = Path(d)/'proof.json'
            proof.write_text('{"status":"PASS"}')
            os.link(proof, Path(d)/'alias.json')
            with self.assertRaises(gate.EvidenceError):
                gate.read_proof(proof)

    def test_recovery_proof_rejects_non_owner_and_shared_write_permissions(self):
        with tempfile.TemporaryDirectory() as d:
            proof = Path(d) / 'proof.json'
            proof.write_text('{"status":"PASS"}')
            for mode in (0o664, 0o646):
                with self.subTest(mode=mode):
                    proof.chmod(mode)
                    with self.assertRaisesRegex(gate.EvidenceError, 'prohibit writes by others'):
                        gate.read_proof(proof)
            proof.chmod(0o644)
            with patch.object(gate.os, 'geteuid', return_value=proof.stat().st_uid + 1):
                with self.assertRaisesRegex(gate.EvidenceError, 'current user'):
                    gate.read_proof(proof)
            self.assertEqual(gate.read_proof(proof)['status'], 'PASS')

    def test_recovery_proof_rejects_same_size_edits_and_path_replacement(self):
        import os
        for change in ('edit', 'replace', 'link', 'mode'):
            with self.subTest(change=change), tempfile.TemporaryDirectory() as d:
                proof = Path(d)/'proof.json'
                proof.write_text('{"status":"PASS"}')
                real_fstat = os.fstat
                changed = False

                def mutate_after_initial_stat(fd):
                    nonlocal changed
                    info = real_fstat(fd)
                    if not changed:
                        changed = True
                        if change == 'edit':
                            proof.write_text('{"status":"FAIL"}')
                        elif change == 'replace':
                            replacement = Path(d)/'replacement.json'
                            replacement.write_bytes(proof.read_bytes())
                            replacement.replace(proof)
                        elif change == 'link':
                            os.link(proof, Path(d)/'alias.json')
                        else:
                            proof.chmod(0o600 if info.st_mode & 0o077 else 0o644)
                    return info

                with patch.object(gate.os, 'fstat', side_effect=mutate_after_initial_stat):
                    with self.assertRaises(gate.EvidenceError):
                        gate.read_proof(proof)
                self.assertTrue(changed)

    def test_oversized_proof_is_rejected_without_parsing(self):
        with tempfile.TemporaryDirectory() as d:
            proof = Path(d) / 'huge.json'
            proof.write_bytes(b'{' + b' ' * 65536 + b'}')
            with self.assertRaises(gate.EvidenceError):
                gate.read_proof(proof)

    def test_failing_rerun_removes_old_pass(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d)
            output=root/'result.json'
            output.write_text('{"status":"PASS"}')
            code=gate.main(['--business',str(root/'missing.json'),
                            '--csms',str(root/'missing2.json'),
                            '--sha',SHA,'--run-id','1234567',
                            '--attempt','1','--output',str(output)])
            self.assertEqual(code,1)
            self.assertFalse(output.exists())

    def test_output_does_not_unlink_special_files_or_unrelated_links(self):
        import os
        with tempfile.TemporaryDirectory() as directory:
            root = Path(directory)
            b, c = root/'business', root/'csms'
            for path, record in zip((b, c), evidence()):
                path.write_text(json.dumps(record))
            target = root/'unrelated'
            target.write_text('preserve')
            link, hardlink, pipe = root/'link', root/'hardlink', root/'pipe'
            link.symlink_to(target)
            os.link(target, hardlink)
            os.mkfifo(pipe)
            for output in (link, hardlink, pipe):
                with self.subTest(output=output):
                    before = output.lstat()
                    self.assertEqual(1, gate.main([
                        '--business', str(b), '--csms', str(c), '--sha', SHA,
                        '--run-id', '1234567', '--attempt', '1', '--output', str(output)]))
                    self.assertEqual(before, output.lstat())
            self.assertEqual('preserve', target.read_text())

    def test_output_alias_cannot_remove_input_proof(self):
        import os
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            business, csms = evidence()
            b, c = root / 'b.json', root / 'c.json'
            b.write_text(json.dumps(business))
            c.write_text(json.dumps(csms))
            expected = b.read_bytes(), c.read_bytes()
            link = root / 'linked.json'
            link.symlink_to(b)
            hardlink = root / 'hardlinked.json'
            os.link(c, hardlink)
            for output in (b, c, link, hardlink):
                with self.subTest(output=output):
                    code = gate.main(['--business', str(b), '--csms', str(c),
                                      '--sha', SHA, '--run-id', '1234567',
                                      '--attempt', '1', '--output', str(output)])
                    self.assertEqual(code, 1)
                    self.assertEqual((b.read_bytes(), c.read_bytes()), expected)
                    self.assertTrue(output.exists())

    def test_invalid_expected_provenance_is_rejected_even_when_both_proofs_match(self):
        for run_id, attempt in (('0', '1'), ('0123', '1'), ('1', '0'),
                                ('1', '01'), ('1' * 21, '1'), ('1', '1' * 11),
                                ('１２３', '1'), ('1', '-1')):
            with self.subTest(run_id=run_id, attempt=attempt):
                b, c = evidence()
                for record in (b, c):
                    record.update(workflow_run_id=run_id, workflow_run_attempt=attempt)
                with self.assertRaisesRegex(gate.EvidenceError, 'provenance invalid'):
                    gate.inspect_proofs(b, c, SHA, run_id, attempt)

    def test_atomic_publication_failure_cannot_leave_old_pass_or_pending_file(self):
        import contextlib
        import io
        with tempfile.TemporaryDirectory() as d:
            root = Path(d)
            b, c = evidence()
            business, csms, output = root/'b.json', root/'c.json', root/'result.json'
            business.write_text(json.dumps(b))
            csms.write_text(json.dumps(c))
            args = ['--business', str(business), '--csms', str(csms), '--sha', SHA,
                    '--run-id', '1234567', '--attempt', '1', '--output', str(output)]
            self.assertEqual(gate.main(args), 0)
            stdout, stderr = io.StringIO(), io.StringIO()
            with patch.object(gate._writer.os, 'replace', side_effect=OSError('synthetic publication failure')):
                with contextlib.redirect_stdout(stdout), contextlib.redirect_stderr(stderr):
                    self.assertEqual(gate.main(args), 1)
            self.assertNotIn('PASS:', stdout.getvalue())
            self.assertIn('FAIL:', stderr.getvalue())
            self.assertFalse(output.exists())
            self.assertFalse(list(root.glob('.*.pending')))
            self.assertEqual(gate.main(args), 0)

    def test_pass_file_generation(self):
        with tempfile.TemporaryDirectory() as d:
            root=Path(d)
            b,c=evidence()
            (root/'b.json').write_text(json.dumps(b))
            (root/'c.json').write_text(json.dumps(c))
            result=root/'result.json'
            code=gate.main(['--business',str(root/'b.json'),
                            '--csms',str(root/'c.json'),
                            '--sha',SHA,'--run-id','1234567',
                            '--attempt','1','--output',str(result)])
            self.assertEqual(code,0)
            self.assertFalse(json.loads(result.read_text())['production_ready'])

if __name__=='__main__':
    unittest.main()
