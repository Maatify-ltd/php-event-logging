#!/usr/bin/env bash
#
# Changes one part of src/ in many small ways and checks that the tests notice, on a disposable database server.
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

# Infection keeps its files in TMPDIR, so two runs at the same time need different ones.
work="$(mktemp -d)"
trap 'rm -rf "${work}"' EXIT
summary="${work}/summary.json"
export EVENT_LOGGING_TEST_SETUP_FAILURES="${work}/setup-failures.txt"

# A change can make a loop endless. The time limit ends such a test after a minute and counts it as failed.
bash tests/Infrastructure/with-mysql.sh env XDEBUG_MODE=coverage TMPDIR="${work}" php -d memory_limit=2G vendor/bin/infection \
  --no-interaction --no-progress --only-covering-test-cases --show-mutations=max --logger-github=false \
  --logger-summary-json="${summary}" --threads="$(getconf _NPROCESSORS_ONLN)" --initial-tests-php-options="-d memory_limit=2G" \
  --test-framework-extra-args="--enforce-time-limit --default-time-limit=60 --stop-on-risky" "$@" "${paths[@]}"

if [[ -s "${EVENT_LOGGING_TEST_SETUP_FAILURES}" ]]; then
  echo "The score is not valid, because some test processes could not use their database:" >&2
  sort -u "${EVENT_LOGGING_TEST_SETUP_FAILURES}" >&2
  exit 1
fi

php -r '
  $stats = is_file($argv[1]) ? json_decode((string) file_get_contents($argv[1]), true)["stats"] ?? null : null;
  if ($stats === null || $stats["totalMutantsCount"] < 1) {
      fwrite(STDERR, "No change was tried.\n");
      exit(1);
  }
  if ($stats["skippedCount"] > 0) {
      fwrite(STDERR, "{$stats["skippedCount"]} changes could not be judged, because their tests normally need longer than the timeout.\n");
      exit(1);
  }
' "${summary}"
