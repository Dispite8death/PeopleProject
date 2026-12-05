#!/bin/sh
set -eu

# Certbot supplies the renewed lineage. Ignore unrelated certificates.
if [ "${RENEWED_LINEAGE:-}" != "/etc/letsencrypt/live/@CERT_NAME@" ]; then
    exit 0
fi

/usr/sbin/nginx -t
/usr/bin/systemctl reload nginx.service
