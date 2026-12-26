#!/usr/bin/env bash

ARGS="$*"

case "$ARGS" in
    "-n -r "*PHP_MAJOR_VERSION*)
      echo "5";
      echo "6";
      echo "40";
      echo "5.6.40-90+ubuntu24.04.1+deb.sury.org+1";
      echo "Linux";
      echo "x86_64";
      echo "8";
      exit 0
      ;;
    *)
      echo "unknown fake php command: $ARGS"
      exit 1
esac
