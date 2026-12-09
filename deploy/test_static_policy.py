"""Не допускает рассогласования доставки файлов и попадания API в static policy."""
import unittest
import deploy


class StaticPolicyTests(unittest.TestCase):
    def setUp(self):
        self.server = (deploy.ROOT / 'server/http_server.py').read_text()
        self.nginx = (deploy.HERE / 'nginx-https.conf').read_text()

    def test_all_twenty_assets_match_closed_policy(self):
        self.assertEqual(len(deploy.WEB), 21)
        deploy.validate_static_policy(self.server, self.nginx, deploy.WEB)

    def test_server_or_upload_list_missing_module_fails(self):
        shortened = tuple(name for name in deploy.WEB if name != 'markdown.js')
        with self.assertRaises(ValueError):
            deploy.validate_static_policy(self.server, self.nginx, shortened)

    def test_new_asset_outside_static_zone_fails(self):
        missing = self.nginx.replace('|markdown\\.css', '')
        with self.assertRaises(ValueError):
            deploy.validate_static_policy(self.server, missing, deploy.WEB)

    def test_generic_static_regex_cannot_include_protected_endpoints(self):
        import re
        greedy = re.sub(r'location ~ \S+ \{', 'location ~ ^/.*$ {', self.nginx)
        with self.assertRaises(ValueError):
            deploy.validate_static_policy(self.server, greedy, deploy.WEB)

    def test_unknown_extra_file_is_rejected(self):
        extra = self.nginx.replace('|markdown\\.css)', '|markdown\\.css|hidden\\.js)')
        with self.assertRaises(ValueError):
            deploy.validate_static_policy(self.server, extra, deploy.WEB)


if __name__ == '__main__':
    unittest.main()
