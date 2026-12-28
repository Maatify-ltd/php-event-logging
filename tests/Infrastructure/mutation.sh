#!/usr/bin/env bash
#
# Changes one part of src/ in many small ways and checks that the tests notice, on a disposable MySQL server.
# Usage: bash tests/Infrastructure/mutation.sh PART [INFECTION_OPTION...]
# PART is the directory of a domain, such as AuditTrail, or Shared for every other directory of src/.

set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")/../.."

part="${1:-}"
paths=()
shared=()
for directory in src/*/; do
  case "$(basename -- "${directory}")" in
    AuditTrail | AuthoritativeAudit | BehaviorTrace | DeliveryOperations | DiagnosticsTelemetry | SecuritySignals)
      [[ "${directory}" != "src/${part}/" ]] || paths=("${directory}")
      ;;
    *) shared+=("${directory}") ;;
  esac
done
[[ "${part}" != "Shared" ]] || paths=("${shared[@]}")
if [[ ${#paths[@]} -eq 0 ]]; then
  echo "Usage: mutation.sh PART [INFECTION_OPTION...], where PART is the directory of a domain in src/, or Shared" >&2
  exit 64
fi
shift

summary="$(mktemp)"
trap 'rm -f "${summary}"' EXIT

# A change can make a loop endless. The time limit ends such a test after a minute and counts it as failed.
bash tests/Infrastructure/with-mysql.sh env XDEBUG_MODE=coverage php -d memory_limit=2G vendor/bin/infection \
  --no-interaction --no-progress --only-covering-test-cases --show-mutations=max --logger-github=false \
  --logger-summary-json="${summary}" --threads="$(getconf _NPROCESSORS_ONLN)" --initial-tests-php-options="-d memory_limit=2G" \
  --test-framework-extra-args="--enforce-time-limit --default-time-limit=60 --stop-on-risky" "$@" "${paths[@]}"

php -r '
  $stats = json_decode((string) file_get_contents($argv[1]), true)["stats"] ?? null;
  if ($stats === null || $stats["totalMutantsCount"] < 1) {
      fwrite(STDERR, "No change was tried.\n");
      exit(1);
  }
  if ($stats["skippedCount"] > 0) {
      fwrite(STDERR, "{$stats["skippedCount"]} changes were not tried, because their tests need longer than the timeout.\n");
      exit(1);
  }
' "${summary}"
