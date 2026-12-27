#!/bin/bash
set -e

# Runtime paddleocr version switching
# PADDLEOCR_VERSION env var controls which version is used:
#   "" or "latest" → image default (already installed)
#   "2.7.3"       → pip install paddleocr==2.7.3
#   "3.7.0"       → pip install paddleocr[doc-parser]==3.7.0

if [ -n "$PADDLEOCR_VERSION" ] && [ "$PADDLEOCR_VERSION" != "latest" ]; then
    echo "entrypoint: installing paddleocr==$PADDLEOCR_VERSION ..."
    if echo "$PADDLEOCR_VERSION" | grep -qE '^3\.'; then
        pip install --retries 10 --timeout 300 "paddleocr[doc-parser]==$PADDLEOCR_VERSION"
    else
        pip install --retries 10 --timeout 300 "paddleocr==$PADDLEOCR_VERSION"
    fi
    echo "entrypoint: paddleocr==$PADDLEOCR_VERSION installed"
fi

exec "$@"
