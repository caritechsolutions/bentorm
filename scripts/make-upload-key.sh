#!/usr/bin/env bash
# Makes the Google Play upload key for the Ride Coop apps (one key, used for both the rider and the driver app).
# Run once:   curl -fsSL ".../scripts/make-upload-key.sh?$(date +%s)" | sudo bash
# It never overwrites an existing key and never prints the password or the key itself.
# Only the certificate (public) and its fingerprints are shown: that is what Google asks for in "Request reset".
set -euo pipefail
DIR="${UPLOAD_KEY_DIR:-/root/ridecoop-upload-key}"
JKS="$DIR/upload-keystore.jks"; PASS="$DIR/upload-password.txt"; PEM="$DIR/upload_certificate.pem"; B64="$DIR/upload-keystore.base64.txt"
[ "$(id -u)" = 0 ] || { echo "Run with sudo."; exit 1; }
if ! command -v keytool >/dev/null 2>&1; then
  echo "Installing keytool (Java runtime, headless)..."
  apt-get -o DPkg::Lock::Timeout=600 update -qq
  DEBIAN_FRONTEND=noninteractive apt-get -o DPkg::Lock::Timeout=600 install -y -qq default-jre-headless >/dev/null
fi
umask 077; mkdir -p "$DIR"; chmod 700 "$DIR"
if [ -f "$JKS" ]; then
  echo "A key already exists in $DIR - keeping it (nothing changed)."
else
  head -c 24 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$PASS"
  keytool -genkeypair -alias upload -keyalg RSA -keysize 2048 -validity 10950 -storetype PKCS12 \
    -keystore "$JKS" -storepass:file "$PASS" -dname "CN=Ride Coop, O=Caritech Solutions Inc., C=BB" >/dev/null 2>&1
  echo "New upload key made."
fi
keytool -exportcert -rfc -alias upload -keystore "$JKS" -storepass:file "$PASS" -file "$PEM" >/dev/null 2>&1
base64 -w0 "$JKS" > "$B64"
chmod 600 "$JKS" "$PASS" "$B64"; chmod 644 "$PEM"
echo "UPLOADKEY-BEGIN"
echo "folder: $DIR"
keytool -list -v -alias upload -keystore "$JKS" -storepass:file "$PASS" 2>/dev/null | grep -E "SHA1:|SHA256:|Valid from" | sed 's/^[[:space:]]*//'
echo "certificate file (public, this is what Google asks for): $PEM"
cat "$PEM"
echo "UPLOADKEY-END"
echo "Keep a copy of the folder $DIR somewhere safe. Do not share upload-keystore.jks, upload-keystore.base64.txt or upload-password.txt."
