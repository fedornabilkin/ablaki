#!/usr/bin/env bash
# No network or Docker. The data-path tests use a separate disposable PostgreSQL fixture.
set -Eeuo pipefail
stage=$(pwd -P)
for scenario in normal old_pending stale_snapshot failed_drain changed_plan uncertain_commit; do
  root=$(mktemp -d)
  (
    cd "$root"
    mkdir ctl deploy
    touch ctl/operator.lock ctl/writers.lock docker-compose.yaml deploy/php-drain.sh
    exec 8<ctl/operator.lock
    flock -n 8
    control=$root/ctl
    base=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
    actual=$base yard_base=$base previous_lock=''
    expected_sha=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb
    printf '%s' "$base" > head
    if [[ "$scenario" == old_pending ]]; then touch ctl/world-release.pending; fi
    git() {
      if [[ "$1" == merge ]]; then
        [[ -s ctl/paused && -s stop && -s socket && -f cron ]]
        printf '%s' "$expected_sha" > head
      else cat head; fi
    }
    docker() {
      case "$1" in
        volume) echo "$base" ;;
        inspect)
          case "$*" in
            *State.Running*) if [[ -s stop ]]; then echo false; else echo true; fi ;;
            *Image*) echo fixture ;;
            *) echo production ;;
          esac ;;
        ps) : ;;
        run) if [[ "$scenario" == stale_snapshot ]]; then echo 1000000000; else date +%s; fi ;;
        stop) if [[ "$*" == *worker* ]]; then echo 1 > stop; else echo 1 > socket; fi ;;
        start) [[ ! -f ctl/paused ]]; : > stop; : > socket ;;
        *) exit 1 ;;
      esac
    }
    docker-compose() {
      case "$*" in
        *'service cron status'*) [[ ! -f cron ]] ;;
        *'service cron stop'*) touch cron ;;
        *'service cron start'*) mv cron resumed ;;
        *'YARD_MODE='*)
          cat >/dev/null
          if [[ -e ctl/paused ]]; then
            [[ -f cron && -s stop && -s socket ]] || exit 2
            if flock -sn ctl/writers.lock true; then exit 3; fi
          fi
          case "$*" in
            *'YARD_MODE=preview'*)
              if [[ -e ctl/paused && "$scenario" == changed_plan ]]; then exit 1; fi
              echo 'YARD_PREVIEW 5 41 23 14 4 15 3 45 450' ;;
            *'YARD_MODE=apply'*)
              [[ -f migration && -s ctl/paused && ! -f moved ]] || exit 4
              touch moved
              if [[ "$scenario" == uncertain_commit ]]; then exit 1; fi
              echo 'YARD_APPLIED 14 4 18' ;;
            *'YARD_MODE=verify'*)
              [[ -f moved && -s ctl/paused ]] || exit 5
              touch verified
              echo 'YARD_VERIFIED 41 0 0 151 23 45 450' ;;
          esac ;;
        *world-update*) [[ -s ctl/paused && "$(cat head)" == "$expected_sha" ]]; touch migration ;;
        *'php sh'*) [[ "$scenario" != failed_drain ]] ;;
        *) exit 2 ;;
      esac
    }
    curl() { :; }
    python3() { :; }
    sleep() { :; }
    df() { echo 'fixture 0 0 4000000'; }
    # Keep errexit enabled in the release logic even when testing expected failures.
    set +e
    (set -e; source "$stage/deploy/yard/window.sh") > result 2>&1
    rc=$?
    set -e
    case "$scenario" in
      normal) [[ "$rc" == 0 && -f verified && -f resumed && ! -s stop && ! -f ctl/paused && ! -e ctl/world-release.pending ]] ;;
      uncertain_commit) [[ "$rc" != 0 && -f moved && -s ctl/paused && -f cron && -s stop && -s socket ]] ;;
      failed_drain|changed_plan) [[ "$rc" != 0 && "$(cat head)" == "$base" && ! -s stop && ! -f ctl/paused && ! -f cron ]] ;;
      *) [[ "$rc" != 0 && ! -f stop && ! -f moved ]] ;;
    esac
    echo "PASS guarded yard window $scenario"
  )
done
