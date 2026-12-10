"""Windows-security policy и WinAPI contract stubs; nativeWindows отмечен отдельным skip."""
import ctypes as c
import os
from pathlib import Path,PureWindowsPath
from types import SimpleNamespace
import tempfile
import unittest
import subprocess
import sys
from unittest.mock import Mock,patch
import windows_security as ws

SID='S-1-5-21-1000'
FULL=0x1F01FF


class WindowsPolicyTests(unittest.TestCase):
    def test_only_owner_system_and_administrators_with_explicit_owner_access(self):
        ws.validate_acl(SID,[(0,FULL,SID),(0,FULL,'S-1-5-18'),(0,FULL,'S-1-5-32-544')],SID)
        for owner,aces in [('S-1-5-21-999',[(0,FULL,SID)]),(SID,[]),
                           (SID,[(0,FULL,'S-1-1-0'),(0,FULL,SID)]),
                           (SID,[(0,FULL,'S-1-5-32-545'),(0,FULL,SID)]),
                           (SID,[(1,FULL,SID)]),(SID,[(9,FULL,SID)]),
                           (SID,[(0,0x80000000,SID)])]:
            with self.subTest(owner=owner,aces=aces),self.assertRaises(OSError):
                ws.validate_acl(owner,aces,SID)

    def test_local_drive_paths_only_no_devices_ads_junction_namespaces_or_aliases(self):
        for value in ['C:\\Users\\Имя\\state\\config.json','D:\\Own project\\file.json']:
            ws.validate_local_path(PureWindowsPath(value))
        for value in ['C:relative','\\\\server\\share\\file','\\\\?\\C:\\file',
                      'C:\\state\\file:stream','C:\\state\\NUL.txt','C:\\state\\COM1',
                      'C:\\state\\LPT².txt','C:\\state\\name.','C:\\state\\name ',
                      'C:\\state\\..\\other','C:\\state\\a?b']:
            with self.subTest(path=value),self.assertRaises(OSError):
                ws.validate_local_path(PureWindowsPath(value))

    def test_private_security_descriptor_is_protected_and_inheritable_only_for_dirs(self):
        seen=[]
        def convert(sddl,revision,out,size):
            seen.append(sddl);c.cast(out,c.POINTER(c.c_void_p))[0]=c.c_void_p(1234);return 1
        fake=SimpleNamespace(ConvertStringSecurityDescriptorToSecurityDescriptorW=convert)
        with patch.object(ws,'_api',return_value=(object(),fake)),patch.object(ws,'current_user_sid',return_value=SID):
            attributes,_=ws._attributes(True)
            self.assertFalse(attributes.inherit)
            self.assertIn('D:P(A;OICI;FA;;;'+SID+')',seen[-1])
            self.assertNotIn('WD',seen[-1]);self.assertNotIn('AU',seen[-1])
            ws._attributes(False)
            self.assertIn('D:P(A;;FA;;;'+SID+')',seen[-1])
            self.assertNotIn('OICI',seen[-1])

    def test_current_sid_uses_process_token_not_config_value(self):
        kernel=SimpleNamespace(GetCurrentProcess=lambda:987)
        with patch.object(ws,'_api',return_value=(kernel,object())),patch.object(ws,'process_user_sid',return_value=SID) as sid:
            self.assertEqual(ws.current_user_sid(),SID);sid.assert_called_once_with(987)

    def test_reparse_ancestor_is_rejected(self):
        kernel=SimpleNamespace(GetFileAttributesW=lambda value:0x410 if 'junction' in value else 0x10)
        with patch.object(ws,'_api',return_value=(kernel,object())):
            with self.assertRaisesRegex(OSError,'unsafe_private_path'):
                ws._no_reparse(PureWindowsPath('C:\\junction\\state\\file'))

    def test_new_file_requests_create_new_security_from_birth_no_delete_sharing(self):
        kernel=SimpleNamespace(CreateFileW=Mock(return_value=123),LocalFree=Mock(),CloseHandle=Mock())
        attributes=ws.SecurityAttributes();descriptor=c.c_void_p(456)
        with patch.object(ws,'_api',return_value=(kernel,object())),patch.object(ws,'_absolute',return_value=PureWindowsPath('C:\\safe\\new')):
            with patch.object(ws,'_no_reparse'),patch.object(ws,'_attributes',return_value=(attributes,descriptor)):
                with patch.object(ws,'_check_acl') as acl,patch.object(ws,'_descriptor_fd',return_value=42),patch.object(c,'get_last_error',return_value=0,create=True):
                    self.assertEqual(ws.open_private_new('ignored'),42)
                    args=kernel.CreateFileW.call_args.args
                    self.assertEqual(args[4],1)
                    self.assertTrue(args[5]&0x00200000)
                    self.assertFalse(args[2]&4)
                    self.assertIsNotNone(args[3]);acl.assert_called_once_with(123)
        kernel.LocalFree.assert_called_once_with(descriptor)

    def test_existing_handle_is_closed_on_acl_failure_not_silently_accepted(self):
        def info(handle,out):
            c.cast(out,c.POINTER(ws.FileInfo)).contents.attributes=0
            return 1
        kernel=SimpleNamespace(CreateFileW=Mock(return_value=123),GetFileInformationByHandle=info,CloseHandle=Mock())
        with patch.object(ws,'_api',return_value=(kernel,object())),patch.object(ws,'_absolute',return_value=PureWindowsPath('C:\\safe\\config')):
            with patch.object(ws,'_no_reparse'),patch.object(ws,'_check_acl',side_effect=OSError('unsafe_private_permissions')):
                with self.assertRaisesRegex(OSError,'unsafe_private_permissions'):
                    ws._checked_handle('ignored')
        kernel.CloseHandle.assert_called_once_with(123)
        self.assertFalse(kernel.CreateFileW.call_args.args[2]&4)

    def test_create_file_exists_code_preserved_before_localfree_resets_last_error(self):
        kernel=SimpleNamespace(CreateFileW=Mock(return_value=c.c_void_p(-1).value),LocalFree=Mock())
        with patch.object(ws,'_api',return_value=(kernel,object())),patch.object(ws,'_absolute',return_value=PureWindowsPath('C:\\safe\\exists')):
            with patch.object(ws,'_no_reparse'),patch.object(ws,'_attributes',return_value=(ws.SecurityAttributes(),c.c_void_p(1))):
                with patch.object(c,'get_last_error',return_value=183,create=True):
                    with self.assertRaises(FileExistsError):ws.open_private_new('ignored')


@unittest.skipUnless(os.name=='nt','Native Windows ACL unavailable on Linux; run on target OS')
class NativeWindowsSecurityTests(unittest.TestCase):
    def test_real_private_directory_file_and_utf8(self):
        from private_files import ensure_private_directory,atomic_private_json,read_private_json,assert_private
        with tempfile.TemporaryDirectory() as temp:
            directory=Path(temp)/'private'
            ensure_private_directory(directory);assert_private(directory,True)
            path=directory/'проверка.json'
            atomic_private_json(path,{'text':'Привет🙂'})
            assert_private(path)
            self.assertEqual(read_private_json(path),{'text':'Привет🙂'})

    def test_real_windows_second_process_exclusion_and_release(self):
        from private_files import ensure_private_directory
        from instance_lock import InstanceLock
        with tempfile.TemporaryDirectory() as temp:
            state=Path(temp)/'private';ensure_private_directory(state)
            lock=InstanceLock(state)
            code='from instance_lock import InstanceLock; import sys; lock=InstanceLock(sys.argv[1]); lock.close()'
            args=[sys.executable,'-c',code,str(state)]
            env={**os.environ,'PYTHONPATH':str(Path(__file__).parent),'PYTHONDONTWRITEBYTECODE':'1'}
            self.assertNotEqual(subprocess.run(args,env=env,capture_output=True,timeout=10).returncode,0)
            lock.close()
            self.assertEqual(subprocess.run(args,env=env,capture_output=True,timeout=10).returncode,0)


if __name__=='__main__':unittest.main()
