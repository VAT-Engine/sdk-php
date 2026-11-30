#!/usr/bin/env bash
set -euo pipefail

probe_dir=$(mktemp -d)
trap 'rm -rf -- "$probe_dir"' EXIT
cc -Wall -Wextra -Werror -fPIC -shared tests/support/dns-stall.c -ldl -o "$probe_dir/dns-stall.so"
preload="$probe_dir/dns-stall.so"

# PHP loads shared extensions with RTLD_DEEPBIND on glibc. Resolve libcurl's symbols
# at process startup so that dynamically and statically linked ext-curl use the same test shim.
curl_extension="$(php -r 'echo ini_get("extension_dir");')/curl.so"
if [[ -f "$curl_extension" ]]; then
    curl_library=$(ldd "$curl_extension" | awk '$1 ~ /^libcurl\.so(\.|$)/ && $2 == "=>" {print $3}')
    [[ -f "$curl_library" ]]
    preload="$preload:$curl_library"
fi

LD_PRELOAD="$preload" LD_BIND_NOW=1 php tests/support/dns-deadline.php "$probe_dir"
LD_PRELOAD="$preload" LD_BIND_NOW=1 php tests/support/dns-admission.php "$probe_dir"
LD_PRELOAD="$preload" LD_BIND_NOW=1 php tests/support/dns-admission.php "$probe_dir" fresh-worker
