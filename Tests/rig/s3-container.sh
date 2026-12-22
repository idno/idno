#!/usr/bin/env bash
# Runs inside the PHP container that Tests/rig/s3.sh starts: waits for the S3 service , then runs the file
# store's test (Tests/Storage/S3ServiceTest) on the test rig in its SQLite mode (composer test:up), as CI's sqlite
# job runs the suite. The test must RUN, not skip (Tests/rig/s3-check.php). The exit status is non-zero when the
# service never answered, the test failed, or it did not run.
set -uo pipefail

cd /app
ready=0
for _ in $(seq 1 60); do
    # Up when it answers at all: an unsigned request is refused (403), which is an answer.
    if php -r '@file_get_contents(getenv("IDNO_TEST_S3_ENDPOINT") . "/", false, stream_context_create(["http" => ["timeout" => 2, "ignore_errors" => true]])); exit(empty($http_response_header) ? 1 : 0);'; then
        ready=1
        break
    fi
    sleep 1
done
if [ "$ready" -ne 1 ]; then
    echo "The S3 service did not start." >&2
    exit 1
fi

status=0
composer test:up || exit 1
composer test -- Tests/Storage/S3ServiceTest.php --log-junit /tmp/s3.xml || status=$?
composer test:down >/dev/null || true
php Tests/rig/s3-check.php /tmp/s3.xml || status=1
exit "$status"
