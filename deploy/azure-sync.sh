#!/usr/bin/env bash
# Installed once by the VM administrator. Never run scripts from incoming releases.
set -euo pipefail
state=/var/lib/fixitpro-sync
site=/var/www/fixitpro
host=fixitpro.eastasia.cloudapp.azure.com
repo=irafayel23/FixItPro_Backup
api=https://api.github.com/repos/$repo
cd "$state"
exec 9>lock
flock -n 9 || exit 0
fetch() { curl --proto '=https' -fsS --max-time 45 "$1"; }
# Check the public Git ref first so idle minutes use no GitHub REST quota.
main_head() {
  fetch "https://github.com/$repo.git/info/refs?service=git-upload-pack" |
    python3 -c '
import re,sys
ref=re.search(rb"([0-9a-f]{40}) refs/heads/main(?:\x00|\n)",sys.stdin.buffer.read())
if not ref:
    sys.exit("Missing main ref")
print(ref[1].decode())'
}
pending=$(main_head)
[[ "$pending" != "$(cat current 2>/dev/null || true)" ]] || exit 0
sha=$(fetch "$api/actions/workflows/azure.yml/runs?branch=main&event=push&per_page=1" |
  python3 -c '
import json,sys
runs=json.load(sys.stdin)["workflow_runs"]
if runs:
    r=runs[0]
    if (r["conclusion"]=="success" and r["head_branch"]=="main" and
        r["head_repository"]["id"]==1493979258 and r["event"]=="push"):
        print(r["head_sha"])')
[[ "$sha" == "$pending" ]] || exit 0
[[ "$sha" =~ ^[a-f0-9]{40}$ && -f "$site/includes/config.local.php" ]]
work=$(mktemp -d "$state/stage.XXXXXXXX")
trap 'rm -rf -- "$work"' EXIT
mkdir "$work/app"
fetch "https://codeload.github.com/$repo/tar.gz/$sha" > "$work/src.tgz"
# Extract only regular application files. Never follow links or replace runtime data.
python3 - "$work" "$sha" <<'PY'
import pathlib,sys,tarfile,shutil
work=pathlib.Path(sys.argv[1])
prefix="FixItPro_Backup-"+sys.argv[2]+"/"
with tarfile.open(work/"src.tgz") as archive:
    for f in archive:
        if not f.isfile() or not f.name.startswith(prefix):
            continue
        path=pathlib.PurePosixPath(f.name[len(prefix):])
        if path.is_absolute() or ".." in path.parts:
            raise ValueError("Unsafe archive path")
        if path.parts[0] not in ("admin","api","assets","cron","customer","includes","worker"):
            if len(path.parts)!=1 or path.suffix!=".php":
                continue
        if (str(path).startswith("assets/uploads/") or
            str(path).startswith("includes/config.local") or
            any(p.startswith(".") for p in path.parts)):
            continue
        target=work/"app"/path
        target.parent.mkdir(parents=True,exist_ok=True)
        with target.open("xb") as dst:
            shutil.copyfileobj(archive.extractfile(f),dst)
PY
for file in index.php login.php register.php includes/config.php assets/css/main.css; do
  test -s "$work/app/$file"
done
find "$work/app" -name '*.php' -print0 | xargs -0 -n1 -P2 php -n -l >/dev/null
# Refuse a superseded commit even if a newer workflow is queued.
head=$(main_head)
[[ "$sha" == "$head" ]] || exit 0
# Snapshot code only. Restore changed files and remove newly installed files on failure.
exclude=(--exclude=/storage --exclude=/vendor --exclude=/assets/uploads --exclude=/includes/config.local.php)
mkdir "$work/before"
rsync -a "${exclude[@]}" "$site/" "$work/before/"
rollback() {
  rsync -a --delete "${exclude[@]}" "$work/before/" "$site/"
  echo "Restored previous code after failed deployment of $sha" >&2
}
trap rollback ERR
rsync -rc --delay-updates --chmod=D755,F644 "$work/app/" "$site/"
for page in login.php register.php index.php; do
  curl -fsS --max-time 20 --resolve "$host:443:127.0.0.1" "https://$host/$page" -o "$work/page"
  grep -qi '<h1' "$work/page"
done
echo "$sha" > "$work/version"
install -m 644 "$work/version" "$site/assets/revision.txt"
mv "$work/version" current
trap - ERR
rsync -a --delete "$work/before/" previous/
echo "Deployed $sha"
