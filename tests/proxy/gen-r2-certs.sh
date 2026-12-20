#!/bin/sh
# Sertifikat uji untuk fake-r2 TLS (127.0.0.1): CA + leaf (SAN IP:127.0.0.1, DNS:localhost) di $1.
# Caddy di container tes mempercayai CA ini (R2_CA: ditambahkan ke /etc/ssl/certs/ca-certificates.crt).
set -e
DIR="${1:?dir}"
mkdir -p "$DIR"
if [ ! -s "$DIR/ca.pem" ] || [ ! -s "$DIR/server.pem" ]; then
  openssl req -x509 -newkey rsa:2048 -nodes -keyout "$DIR/ca.key" -out "$DIR/ca.pem" -days 30 \
    -subj "/CN=kamalan-v4-test-r2-ca" -addext "basicConstraints=critical,CA:TRUE" -addext "keyUsage=critical,keyCertSign,cRLSign" >/dev/null 2>&1
  openssl req -newkey rsa:2048 -nodes -keyout "$DIR/server.key" -out "$DIR/server.csr" -subj "/CN=127.0.0.1" >/dev/null 2>&1
  printf 'subjectAltName=IP:127.0.0.1,DNS:localhost\nbasicConstraints=CA:FALSE\nkeyUsage=digitalSignature,keyEncipherment\nextendedKeyUsage=serverAuth\n' > "$DIR/ext.cnf"
  openssl x509 -req -in "$DIR/server.csr" -CA "$DIR/ca.pem" -CAkey "$DIR/ca.key" -CAcreateserial -out "$DIR/server.pem" -days 30 -extfile "$DIR/ext.cnf" >/dev/null 2>&1
fi
ls "$DIR/ca.pem" "$DIR/server.pem" "$DIR/server.key" >/dev/null
