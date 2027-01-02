#!/usr/bin/env bash
set -Eeuo pipefail
umask 022

die() { printf '::error title=Backend deployment failed::%s\n' "$*" >&2; exit 1; }
phase='Checking the checkout'
trap 'code=$?; printf "::error title=Backend deployment failed::%s (line %s, exit %s)\n" "$phase" "$LINENO" "$code" >&2' ERR
repo=${1:?Repository path is required}
branch=${2:-master}
target=${3:-production}
expected_sha=${4:-}
release_base=${5:-}
unset TEST_PREVIOUS_LOCK
[[ "$target" = production || "$target" = test ]] || die 'Invalid deployment environment'
[[ "$target" != production || "$branch" = master ]] || die 'Production only accepts master'
[[ "$repo" = /* && "$repo" != / && -d "$repo/.git" ]] || die 'An existing checkout is required'
cd "$repo"
repo=$(pwd -P)
# Trust only this checkout for this process; keep compatibility with the VPS Git.
git() { command git -c safe.directory="$repo" "$@"; }
git check-ref-format --branch "$branch" >/dev/null
[[ "$(git rev-parse --show-toplevel)" = "$repo" ]] || die 'Repository path mismatch'

phase='Preparing the checkout'
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  stash_message="deploy: $target/$branch $(date -u '+%Y-%m-%d %H:%M:%S UTC')"
  printf '[backend-deploy] stashing local changes: %s\n' "$stash_message"
  git -c user.name='Ablaki deploy' -c user.email='deploy@ablaki.ru' stash push -m "$stash_message"
fi
git fetch --prune origin "$branch"
if [[ -n "$expected_sha" ]]; then
  [[ "$expected_sha" =~ ^[0-9a-f]{40}$ && "$(git rev-parse FETCH_HEAD)" = "$expected_sha" ]] || die 'The branch advanced beyond this checked release; use the newer run'
fi
if [[ "$(git symbolic-ref --quiet --short HEAD || true)" != "$branch" ]]; then
  checkout_ref="origin/$branch"
  if git show-ref --verify --quiet "refs/heads/$branch"; then checkout_ref=$branch; fi
  # Historical CRLF blobs can stay dirty after stash when newer attributes
  # normalize them to LF. Stage only those target blobs; never force checkout.
  if ! git diff --quiet; then
    git diff --cached --quiet || die 'Staged changes remain after preserving the checkout'
    git diff --ignore-cr-at-eol --quiet || die 'Local content changes remain after preserving the checkout'
    mapfile -d '' -t eol_paths < <(git diff --name-only -z)
    git checkout "$checkout_ref" -- "${eol_paths[@]}"
  fi
  if git show-ref --verify --quiet "refs/heads/$branch"; then
    git checkout "$branch"
  else
    git checkout -b "$branch" "origin/$branch"
  fi
fi
[[ "$(git symbolic-ref --quiet --short HEAD)" = "$branch" ]] || die 'Unable to switch the VPS checkout to the requested branch'

phase='git pull'
printf '[backend-deploy] git pull (%s, %s)\n' "$target" "$branch"
git pull --ff-only origin "${expected_sha:-$branch}"
if [[ -n "$expected_sha" ]]; then
  [[ "$expected_sha" =~ ^[0-9a-f]{40}$ && "$(git rev-parse HEAD)" = "$expected_sha" ]] || die 'Checkout no longer matches the checked release; use the newer run'
fi

if [[ "$target" = test && "$repo" = /var/code/ablaki && -f deploy/postgresql/test_cluster.py ]]; then
  phase='Checking the existing test PostgreSQL service before Compose'
  python3 -B deploy/postgresql/test_cluster.py
  # Use the last successful release even on retries after the checkout advanced.
  if [[ -f /opt/ablaki-backend-test/postgresql16/active ]]; then
    phase='Checking the live test release base'
    [[ "$release_base" =~ ^[0-9a-f]{40}$ ]] || die 'Live test needs a verified release base'
    git merge-base --is-ancestor "$release_base" HEAD
    if [[ ( "$release_base" = 9ff554ea3adae5d236f16f4059ac09f8a7b1fae1 || "$release_base" = 50314e2961d5b53a2b30988a7e319fe76e749962 || "$release_base" = 249897ff20f1f0cbff928d3edce3347629126ee8 || "$release_base" = 77b52ce99250788378fa0e6d3d866a777ebf740f ) && -e /opt/ablaki-backend-test/world-activation.pending ]]; then
      die 'Incremental migration requires an active test installation'
    fi
    if ! git diff --quiet "$release_base" HEAD -- yii2/composer.lock; then
      git diff --quiet "$release_base" HEAD -- docker docker-compose.yaml yii2 ':!yii2/composer.lock' ':!yii2/tests' || die 'Release the dependency patch separately'
      [[ ! -e /opt/ablaki-backend-test/world-activation.pending ]] || die 'Pending world activation'
      TEST_PREVIOUS_LOCK=$(git show "$release_base:yii2/composer.lock" | sha256sum | cut -d' ' -f1)
      export TEST_PREVIOUS_LOCK
    fi
  fi
fi

if [[ -f deploy/php-runtime-upgrade.sh ]]; then
  phase='Installing the verified PHP runtime'
  bash deploy/php-runtime-upgrade.sh "$repo" "$target"
fi

if [[ "$target" = test && "$repo" = /var/code/ablaki && -f /opt/ablaki-backend-test/world-activation.pending ]]; then
  printf '[backend-deploy] World activation is pending; keep writers stopped until the resume step.\n'
  bash deploy/world-open-test.sh "${PROFILE_MODE:-changed}" "${PROFILE_AUTHOR:-fedornabilkin}"
  exit 0
fi

if [[ -z "${TEST_PREVIOUS_LOCK:-}" ]]; then
  phase='make up'
  printf '[backend-deploy] make up\n'
  make up
fi
if [[ "$target" = test && "$repo" = /var/code/ablaki && -f deploy/world-open-test.sh ]]; then
  phase='Test readiness and changed profile'
  bash deploy/world-open-test.sh "${PROFILE_MODE:-changed}" "${PROFILE_AUTHOR:-fedornabilkin}" "$release_base"
fi
printf '[backend-deploy] Release ready\n'
