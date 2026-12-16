"""Host-independent checks for the simulator retry safety boundary."""
import importlib.util
import io
import json
import subprocess
import tempfile
import unittest
from contextlib import redirect_stderr
from unittest.mock import patch
from importlib.machinery import SourceFileLoader
from pathlib import Path

loader = SourceFileLoader('ios_ci', str(Path(__file__).with_name('test-ios-ci')))
spec = importlib.util.spec_from_loader(loader.name, loader)
module = importlib.util.module_from_spec(spec)
loader.exec_module(module)


class SimulatorBoundaryTest(unittest.TestCase):
    startup = 'Xcode build done.\nWaiting for VM Service port to be available...'

    def test_only_pre_dart_vm_startup_is_retryable(self):
        self.assertTrue(module.may_recover_startup(124, self.startup))
        self.assertFalse(module.may_recover_startup(0, self.startup))
        self.assertFalse(module.may_recover_startup(1, 'Xcode build failed'))
        for marker in ('DEVICE: clearing isolated Keychain entry',
                       'Connecting to service protocol: synthetic',
                       'TestFailure', 'Expected:', 'Some tests failed'):
            self.assertFalse(module.may_recover_startup(124, self.startup + marker))

    def test_a_zero_exit_without_device_assertions_is_not_success(self):
        self.assertFalse(module.verified_success(0, 'All tests passed!'))
        proof = ('All tests passed!\nDEVICE: Keychain session restored\n'
                 'DEVICE: exact Arabic vendor pricing verified\n'
                 'DEVICE: native vendor onboarding and private PDF preview verified\n'
                 'DEVICE: customer favorites and private catalog status verified\n'
                 'DEVICE: customer map privacy consent navigation verified; no external tiles\n'
                 'DEVICE: consented one-shot GPS and sourced charging-stop route verified; synthetic platform/provider\n'
                 'DEVICE: coupon discovery and uncertain receipt recovery verified; synthetic TLS fixture\n'
                 'DEVICE: scoped noncash native loyalty evidence verified; synthetic economics\n'
                 'DEVICE: private financial PDF and durable operation storage verified; synthetic document\n'
                 'DEVICE: explicit native subscription enrollment verified; synthetic test billing\n'
                 'DEVICE: private case evidence consent and multipart upload verified; synthetic internal review\n'
                 'DEVICE: scoped Arabic vendor revenue dashboard and private CSV verified; synthetic TLS fixture')
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: native vendor onboarding and private PDF preview verified', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: customer favorites and private catalog status verified', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: customer map privacy consent navigation verified; no external tiles', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: consented one-shot GPS and sourced charging-stop route verified; synthetic platform/provider', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: scoped noncash native loyalty evidence verified; synthetic economics', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: private financial PDF and durable operation storage verified; synthetic document', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: explicit native subscription enrollment verified; synthetic test billing', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: private case evidence consent and multipart upload verified; synthetic internal review', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: coupon discovery and uncertain receipt recovery verified; synthetic TLS fixture', '')))
        self.assertFalse(module.verified_success(0, proof.replace('DEVICE: scoped Arabic vendor revenue dashboard and private CSV verified; synthetic TLS fixture', '')))
        self.assertTrue(module.verified_success(0, proof))
        self.assertFalse(module.verified_success(1, proof))

    def test_missing_diagnostics_do_not_block_owned_simulator_reboot(self):
        device = '11111111-1111-1111-1111-111111111111'
        inventory = json.dumps({
            "devices": {"runtime": [{"udid": device, "name": "CreaBiz-123-1"}]},
        })
        results = [
            subprocess.CompletedProcess([], 0, stdout=inventory),
            subprocess.TimeoutExpired(['simctl', 'screenshot'], 30),
            subprocess.CalledProcessError(1, ['simctl', 'log']),
            subprocess.CompletedProcess([], 0),
            subprocess.CompletedProcess([], 0),
            subprocess.CompletedProcess([], 0),
        ]
        with tempfile.TemporaryDirectory() as directory, redirect_stderr(io.StringIO()) as stderr:
            with patch.dict(module.os.environ, {'GITHUB_RUN_ID': '123', 'GITHUB_RUN_ATTEMPT': '1'}):
                with patch.object(module.subprocess, 'run', side_effect=results) as run:
                    module.reboot_owned(device, Path(directory), 1)

        self.assertIn('screenshot unavailable', stderr.getvalue())
        self.assertIn('Runner log unavailable', stderr.getvalue())
        self.assertEqual(
            [call.args[0][2] for call in run.call_args_list],
            ['list', 'io', 'spawn', 'shutdown', 'boot', 'bootstatus'],
        )

    def test_only_this_ci_runs_named_simulator_can_be_rebooted(self):
        device = '11111111-1111-1111-1111-111111111111'
        devices = {'devices': {'runtime': [{'udid': device, 'name': 'CreaBiz-123-1'}]}}
        self.assertTrue(module.owned_simulator(devices, device, '123', '1'))
        self.assertFalse(module.owned_simulator(devices, device, '456', '1'))
        self.assertFalse(module.owned_simulator(devices, device, '123', '2'))
        self.assertFalse(module.owned_simulator(devices, device, '', '1'))
        self.assertFalse(module.owned_simulator(devices, 'foreign', '123', '1'))


if __name__ == '__main__':
    unittest.main()
