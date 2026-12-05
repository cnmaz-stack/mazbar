#!/bin/sh
# Prépare l'archive à envoyer sur l'hébergement OVH : dist/mazbar-ovh.zip
#   mazbar/        → à mettre dans le dossier du sous-domaine (le site)
#   mazbar-prive/  → à mettre À CÔTÉ, hors du site (configuration secrète et données)
#   .ovhconfig     → à mettre à la racine de l'hébergement (version de PHP)
set -eu
cd "$(dirname "$0")/.."
rm -rf dist && mkdir -p dist/mazbar-ovh
cp -R public dist/mazbar-ovh/mazbar
cp -R ovh/web/. dist/mazbar-ovh/mazbar/
mkdir -p dist/mazbar-ovh/mazbar-prive/donnees
cp ovh/prive/.htaccess ovh/prive/config.example.php dist/mazbar-ovh/mazbar-prive/
cp ovh/.ovhconfig dist/mazbar-ovh/
(cd dist/mazbar-ovh && zip -qr ../mazbar-ovh.zip . -x '.DS_Store')
echo "Archive prête : dist/mazbar-ovh.zip"
