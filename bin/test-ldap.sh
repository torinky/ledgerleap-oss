#!/bin/bash
set -e

exec "$(cd "$(dirname "$0")" && pwd)/sail" test tests/Feature/LdapRealConnectionTest.php "$@"
