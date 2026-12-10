"""Private files и lock: реальные POSIX filesystem/process проверки, без relay/nativeсети."""
import json
import os
from pathlib import Path
import subprocess
import sys
import tempfile
import unittest
from unittest.mock import patch
from private_files import (assert_private,ensure_private_directory,open_private_new,
                           atomic_private_json,read_private_json,safe_basename)
from instance_lock import InstanceLock,_windows_lock


@unittest.skipUnless(os.name=='posix','POSIX permissions/process backend')
class PosixPrivateTests(unittest.TestCase):
    def test_utf8_roundtrip_exact_modes_and_atomic_replacement(self):
        with tempfile.TemporaryDirectory() as temp:
            path=Path(temp)/'private'/'данные.json'
            atomic_private_json(path,{'имя':'Проверка🙂'})
            first=path.stat().st_ino
            self.assertEqual(read_private_json(path),{'имя':'Проверка🙂'})
            self.assertEqual(path.stat().st_mode&0o777,0o600)
            self.assertEqual(path.parent.stat().st_mode&0o777,0o700)
            atomic_private_json(path,{'имя':'Другое'})
            self.assertNotEqual(first,path.stat().st_ino)
            self.assertEqual(read_private_json(path),{'имя':'Другое'})
            self.assertEqual(len(list(path.parent.iterdir())),1)

    def test_symlink_and_foreign_owner_and_wide_mode_rejected(self):
        with tempfile.TemporaryDirectory() as temp:
            path=Path(temp)/'secret.json';atomic_private_json(path,{'x':1})
            link=Path(temp)/'link';link.symlink_to(path)
            with self.assertRaises(OSError):read_private_json(link)
            path.chmod(0o644)
            with self.assertRaisesRegex(OSError,'unsafe_private_permissions'):assert_private(path)
            path.chmod(0o600)
            with patch('private_files.os.getuid',return_value=os.getuid()+1):
                with self.assertRaisesRegex(OSError,'unsafe_private_file'):assert_private(path)
            with self.assertRaises(OSError):atomic_private_json(link,{'x':2})
            self.assertEqual(read_private_json(path),{'x':1})

    def test_exclusive_creation_and_no_descriptor_inheritance(self):
        with tempfile.TemporaryDirectory() as temp:
            path=Path(temp)/'new'
            fd=open_private_new(path)
            self.assertFalse(os.get_inheritable(fd));os.close(fd)
            with self.assertRaises(FileExistsError):open_private_new(path)

    def test_bom_bounds_and_invalid_json_do_not_reflect_secret(self):
        with tempfile.TemporaryDirectory() as temp:
            path=Path(temp)/'config';fd=open_private_new(path)
            os.write(fd,b'\xef\xbb\xbf{"value":"UTF8"}');os.close(fd)
            self.assertEqual(read_private_json(path),{'value':'UTF8'})
            with self.assertRaisesRegex(OSError,'private_json_too_large'):read_private_json(path,3)
            for invalid in ({'x':float('nan')},['not-object']):
                with self.assertRaisesRegex(OSError,'invalid_private_json'):atomic_private_json(path,invalid)
            path.write_bytes(b'{PRIVATE_SYNTHETIC_SECRET')
            with self.assertRaises(OSError) as caught:read_private_json(path)
            self.assertNotIn('PRIVATE_SYNTHETIC_SECRET',str(caught.exception))

    def test_second_process_cannot_lock_until_first_closes(self):
        with tempfile.TemporaryDirectory() as temp:
            lock=InstanceLock(temp)
            script='from instance_lock import InstanceLock; import sys; lock=InstanceLock(sys.argv[1]); lock.close()'
            args=[sys.executable,'-c',script,temp]
            env={**os.environ,'PYTHONPATH':str(Path(__file__).parent),'PYTHONDONTWRITEBYTECODE':'1'}
            second=subprocess.run(args,env=env,capture_output=True,text=True,timeout=10)
            self.assertNotEqual(second.returncode,0)
            lock.close();lock.close()
            self.assertEqual(subprocess.run(args,env=env,capture_output=True,timeout=10).returncode,0)

    def test_process_crash_releases_os_lock_without_pid_file_removal(self):
        with tempfile.TemporaryDirectory() as temp:
            script='from instance_lock import InstanceLock; import sys,os; lock=InstanceLock(sys.argv[1]); os._exit(0)'
            env={**os.environ,'PYTHONPATH':str(Path(__file__).parent),'PYTHONDONTWRITEBYTECODE':'1'}
            subprocess.run([sys.executable,'-c',script,temp],env=env,check=True,timeout=10)
            lock=InstanceLock(temp);lock.close()
            self.assertTrue((Path(temp)/'agent.lock').is_file())


class PortablePolicyTests(unittest.TestCase):
    def test_windows_device_names_and_ads_cannot_become_paths(self):
        for name in ('CON','nul.txt','COM1.json','LPT9','COM¹.txt'):
            self.assertEqual(safe_basename(name,windows=True),'attachment')
        self.assertEqual(safe_basename('name:stream',windows=True),'name_stream')
        self.assertEqual(safe_basename('name.  ',windows=True),'name')
        self.assertEqual(safe_basename('../../файл.txt',windows=True),'файл.txt')

    def test_windows_lock_uses_same_byte_zero_nonblocking_and_unlock(self):
        fake=type('Fake',(),{'LK_UNLCK':0,'LK_NBLCK':2})()
        fake.locking=__import__('unittest.mock',fromlist=['Mock']).Mock()
        with tempfile.TemporaryFile() as stream:
            stream.write(b'lock');stream.flush();stream.seek(3)
            with patch.dict(sys.modules,{'msvcrt':fake}):
                _windows_lock(stream.fileno())
                self.assertEqual(stream.tell(),0)
                _windows_lock(stream.fileno(),True)
            self.assertEqual(fake.locking.call_args_list[0].args,(stream.fileno(),2,1))
            self.assertEqual(fake.locking.call_args_list[1].args,(stream.fileno(),0,1))

    def test_windows_hides_unverified_project_directory_capabilities(self):
        from agent import Agent
        from desktop_transport import DesktopError
        agent=Agent.__new__(Agent);agent.allow_writes=True
        agent.config={'allowProjectRegistration':True};agent.adapter=object()
        with patch('agent.os.name','nt'),patch('agent.ProjectRegistry') as registry:
            self.assertNotIn('project_dirs',agent.capabilities)
            self.assertNotIn('register_project',agent.capabilities)
            self.assertIn('message',agent.capabilities)
            for kind in ('project_dirs','register_project'):
                with self.assertRaisesRegex(DesktopError,'project_registration_disabled'):
                    agent.dispatch(kind,{},'unused')
            registry.assert_not_called()


if __name__=='__main__':unittest.main()
