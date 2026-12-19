#!/bin/sh
# Build dist/fotofilm.zip (Nextcloud app archive: top-level folder "fotofilm").
set -eu
cd "$(dirname "$0")/.."
rm -rf dist/stage dist/fotofilm.zip
mkdir -p dist/stage/fotofilm
# copy release files only (no tests, no git, no dev artefacts)
for f in appinfo lib templates js css img LICENSE README.md CHANGELOG.md composer.json; do
  cp -R "$f" "dist/stage/fotofilm/$f"
done
rm -rf dist/stage/fotofilm/img/demo/.DS_Store
find dist/stage -name '.DS_Store' -delete
(cd dist/stage && zip -qr ../fotofilm.zip fotofilm)
rm -rf dist/stage
echo "Built dist/fotofilm.zip ($(du -h dist/fotofilm.zip | cut -f1))"
unzip -l dist/fotofilm.zip | head -25
