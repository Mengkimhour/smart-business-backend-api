#!/usr/bin/env bash
# Builds the production images and the folder that a server needs. Nothing is uploaded.
#   docker/release/build.sh 1.0.0 /path/to/deployment
# FRONTEND_PATH: folder of the frontend project (default: next to this project).
set -euo pipefail

version="${1:?Give a version, for example 1.0.0}"
out="${2:?Give the folder for the finished files}"
platform="${PLATFORM:-linux/amd64}"
backend="$(cd "$(dirname "$0")/../.." && pwd)"
frontend="$(cd "${FRONTEND_PATH:-$backend/../smart-business-frontend}" && pwd)"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "The version must look like 1.0.0" >&2; exit 1; }

for project in "$backend" "$frontend"; do
    [ -z "$(git -C "$project" status --porcelain)" ] || { echo "$project has changes that are not committed." >&2; exit 1; }
done
mkdir -p "$out"

# --pull and --no-cache: a release always gets the newest security fixes.
# One plain image for one processor type: "docker load" of every Docker version reads it
image() { # name, project, more options...
    local name="$1" project="$2"; shift 2
    docker buildx build --load --pull --no-cache --platform "$platform" --provenance=false --sbom=false \
        --build-arg VERSION="$version" --build-arg REVISION="$(git -C "$project" rev-parse HEAD)" \
        --tag "$name:$version" "$@"
}
image angkor-mart-frontend "$frontend" --file "$frontend/docker/Dockerfile" "$frontend"
image angkor-mart-backend "$backend" --file "$backend/docker/production/Dockerfile" --target production "$backend"
image angkor-mart-backup "$backend" "$backend/docker/production/backup"
docker pull --quiet --platform "$platform" postgres:16-alpine

export_images() { # archive, images...
    local file="$1"; shift
    docker save --platform "$platform" "$@" | gzip -9 > "$out/$file.part"
    mv "$out/$file.part" "$out/$file"
}
export_images "angkor-mart-frontend-$version.tar.gz" "angkor-mart-frontend:$version" &
export_images "angkor-mart-backend-$version.tar.gz" "angkor-mart-backend:$version" &
# The backup image is made from postgres, so both together need the space of one
export_images "angkor-mart-database-$version.tar.gz" "angkor-mart-backup:$version" postgres:16-alpine &
for job in $(jobs -p); do wait "$job"; done

for file in compose.production.yaml .env.production.example DEPLOYMENT.md; do
    sed "s/1\.0\.0/$version/g" "$backend/docker/release/$file" > "$out/$file"
done
cp "$backend/docs/DATA_RECONCILIATION.md" "$out/"
(cd "$out" && sha256sum "angkor-mart-"*"-$version.tar.gz" compose.production.yaml .env.production.example DEPLOYMENT.md DATA_RECONCILIATION.md > SHA256SUMS)
ls -lh "$out"
