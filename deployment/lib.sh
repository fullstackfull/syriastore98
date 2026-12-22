#!/usr/bin/env bash
# Shared by deploy.sh, backup.sh and check-server.sh. Source it from the application's own folder.

log()  { printf '\n\033[1m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m  ! %s\033[0m\n' "$*"; }

# READ ONE KEY FROM .env, AND DO NOT GUESS.
#
# Not parse_ini_file(): a Laravel .env is not an ini file, and php's parser mangles values holding
# `#`, `=` or unquoted special characters -- silently, producing a wrong password and a failed
# backup. Not `source .env` either: that EVALUATES the file, so a value containing $( ) or a
# backtick would run as a command, and the result would depend on which shell invoked the deploy.
#
# This takes the LAST assignment of the key, strips one matching pair of surrounding quotes, and
# returns the rest verbatim. An unquoted value containing a character whose meaning depends on the
# reader is refused rather than guessed at -- single-quote it in .env to make it literal for the
# application and for this script alike.
#
# Answers 1 for an absent key and 2 for a value it will not guess at.
env_get() {
  local key="$1" line value
  line="$(grep -E "^[[:space:]]*${key}[[:space:]]*=" .env | tail -n 1)" || true
  [[ -n "$line" ]] || return 1
  value="${line#*=}"
  value="${value#"${value%%[![:space:]]*}"}"              # ltrim
  value="${value%"${value##*[![:space:]]}"}"              # rtrim
  if [[ $value == \"*\" && ${#value} -ge 2 ]]; then value="${value:1:${#value}-2}"
  elif [[ $value == \'*\' && ${#value} -ge 2 ]]; then value="${value:1:${#value}-2}"
  elif [[ $value == *'$'* || $value == *'`'* ]]; then
    # It reports and returns 2 instead of exiting: this function runs inside $( ), where `exit`
    # kills only the subshell and the caller would carry on with an empty value.
    printf '%s in .env is unquoted and contains $ or a backtick, so its value depends on who reads it. Single-quote it and re-run.\n' "$key" >&2
    return 2
  fi
  printf '%s' "$value"
}

# The value, or nothing for an absent key. A value that env_get refuses still stops the caller.
env_or_empty() { env_get "$1" || [[ $? -eq 1 ]]; }
