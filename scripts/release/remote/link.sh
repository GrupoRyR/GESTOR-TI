# Runs ON THE SERVER, sent on stdin to `bash -s -- <base> <release id>`.
set -euo pipefail
base=$1
id=$2
cd -- "$base"
rel="releases/$id"
if [ ! -d shared/storage ]; then
    cp -a "$rel/storage" shared/storage
fi
for d in app/private app/public framework/cache/data framework/cache/locks framework/sessions framework/views logs; do
    mkdir -p "shared/storage/$d"
done
chmod -R u+rwX shared/storage
rm -rf -- "$rel/storage"
ln -sfn ../../shared/storage "$rel/storage"
ln -sfn ../../shared/.env "$rel/.env"
test -r "$rel/.env" && test -d "$rel/storage/framework/views"
echo "shared .env and storage linked"
