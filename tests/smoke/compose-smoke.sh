#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "$ROOT_DIR"

DEV_PROJECT="fogport-smoke-dev-$$"
PROD_PROJECT="fogport-smoke-prod-$$"
SMOKE_DEV_IMAGE="fogport-smoke-dev:$$"
SMOKE_PROD_IMAGE="fogport-smoke-prod:$$"

compose_down() {
    local project="$1"
    local overlay="$2"
    DB_HOST=postgres DB_DATABASE=fogport_smoke DB_USERNAME=fogport DB_PASSWORD=smoke_cleanup_pwd \
    REDIS_HOST=redis REDIS_PASSWORD=smoke_cleanup_pwd \
    FOGPORT_DEV_IMAGE="$SMOKE_DEV_IMAGE" FOGPORT_APP_IMAGE="$SMOKE_PROD_IMAGE" \
    docker compose -p "$project" -f compose.yaml -f "$overlay" down -v --remove-orphans >/dev/null 2>&1 || true
}

cleanup() {
    set +e
    compose_down "$DEV_PROJECT" compose.dev.yaml
    compose_down "$PROD_PROJECT" compose.prod.yaml
    docker image rm -f "$SMOKE_DEV_IMAGE" "$SMOKE_PROD_IMAGE" >/dev/null 2>&1 || true
}
trap cleanup EXIT

pick_free_port() {
    php -r '
        $s = stream_socket_server("tcp://127.0.0.1:0", $errno, $errstr);
        if (!$s) { fwrite(STDERR, "$errstr\n"); exit(1); }
        $name = stream_socket_get_name($s, false);
        fclose($s);
        echo substr($name, strrpos($name, ":") + 1);
    '
}

wait_http_404() {
    local url="$1"
    local attempts=30
    for _ in $(seq 1 "$attempts"); do
        local body
        body="$(curl -sS --connect-timeout 2 --max-time 5 "$url" 2>/dev/null || true)"
        if [[ "$body" == *'"code":10004'* ]]; then
            return 0
        fi
        sleep 1
    done
    echo "HTTP endpoint did not return expected 404 JSON envelope at $url" >&2
    return 1
}

probe_refresh_pg_redis() {
    local url="$1"
    # 必须为 43 个 base64url 字符（TokenService::REFRESH_TOKEN_PATTERN），才能穿过格式校验并进入 DB::transaction() 查询 PG；
    # 该固定测试串未写入任何测试库，PG 与 Redis 均健康时返回 HTTP 401 + 业务码 20004。
    local token="smoke-nonexistent-refresh-token-0123456789a"
    if [[ ${#token} -ne 43 ]]; then
        echo "Expected 43-char probe token, got ${#token}" >&2
        return 1
    fi
    curl -sS --connect-timeout 2 --max-time 5 \
        -X POST \
        -H 'Content-Type: application/json' \
        -H "X-Forwarded-For: 198.51.100.$((RANDOM % 200 + 10))" \
        -d "{\"refresh_token\":\"$token\"}" \
        -w $'\n%{http_code}' \
        "$url" 2>/dev/null || printf '\n000\n'
}

parse_probe_response() {
    local raw="$1"
    php -r '
        $raw = $argv[1];
        $lines = preg_split("/\r?\n/", rtrim($raw, "\r\n"));
        $status = array_pop($lines);
        $body = implode("\n", $lines);
        $json = json_decode($body, true);
        $code = is_array($json) && array_key_exists("code", $json) ? (string) $json["code"] : "none";
        echo ($status ?? "000") . " " . $code . "\n";
    ' "$raw"
}

wait_pg_redis_reconnect() {
    local url="$1"
    local attempts=20
    local consecutive_ok=0
    local first_probe=""
    # 连续多轮命中真实 PG+Redis 401/20004 以确认依赖恢复后请求可正常通过（单容器多 Worker 下不宣称覆盖全部进程）
    for i in $(seq 1 "$attempts"); do
        local raw parsed status code
        raw="$(probe_refresh_pg_redis "$url")"
        parsed="$(parse_probe_response "$raw")"
        read -r status code <<<"$parsed"
        if [[ -z "$first_probe" ]]; then
            first_probe="status=$status code=$code"
        fi
        if [[ "$status" == "401" && "$code" == "20004" ]]; then
            consecutive_ok=$((consecutive_ok + 1))
            if (( consecutive_ok >= 4 )); then
                echo "  reconnect ok (attempt 1: $first_probe; settled at attempt $i: status=$status code=$code)"
                return 0
            fi
        else
            consecutive_ok=0
            sleep 1
        fi
    done
    echo "App did not recover real PG+Redis 401/20004 probe at $url (attempt 1: $first_probe)" >&2
    return 1
}

assert_no_host_ports() {
    local cid="$1"
    local name="$2"
    local bindings
    bindings="$(docker inspect -f '{{json .HostConfig.PortBindings}}' "$cid")"
    if [[ "$bindings" != "{}" && "$bindings" != "null" ]]; then
        echo "$name unexpectedly published host ports: $bindings" >&2
        return 1
    fi
}

assert_loopback_port_only() {
    local cid="$1"
    local container_port="$2"
    local expected_host_port="$3"
    local actual
    actual="$(docker inspect -f "{{(index (index .NetworkSettings.Ports \"$container_port\") 0).HostIp}}:{{(index (index .NetworkSettings.Ports \"$container_port\") 0).HostPort}}" "$cid")"
    if [[ "$actual" != "127.0.0.1:${expected_host_port}" ]]; then
        echo "Expected $container_port bound strictly to 127.0.0.1:${expected_host_port}, got $actual" >&2
        return 1
    fi
}

DEV_HTTP_PORT="$(pick_free_port)"
DEV_WS_PORT="$(pick_free_port)"
DEV_DB_PORT="$(pick_free_port)"
DEV_REDIS_PORT="$(pick_free_port)"

PROD_HTTP_PORT="$(pick_free_port)"
PROD_WS_PORT="$(pick_free_port)"

echo "[1/5] 验证 Compose 默认项目名、镜像标签与隔离 smoke 标签插值..."
(
    export DB_HOST=postgres DB_DATABASE=fogport_smoke DB_USERNAME=fogport DB_PASSWORD=smoke_dev_pg_pwd_1234567890
    export REDIS_HOST=redis REDIS_PASSWORD=smoke_dev_redis_pwd_1234567890

    dev_cfg="$(docker compose -f compose.yaml -f compose.dev.yaml config)"
    dev_images="$(docker compose -f compose.yaml -f compose.dev.yaml config --images)"
    grep -q '^name: fogport-dev$' <<<"$dev_cfg"
    grep -q 'image: fogport-php:8.3-dev' <<<"$dev_cfg"
    grep -q 'BUILD_ENV: dev' <<<"$dev_cfg"
    grep -qx 'fogport-php:8.3-dev' <<<"$dev_images"

    prod_cfg="$(docker compose -f compose.yaml -f compose.prod.yaml config)"
    prod_images="$(docker compose -f compose.yaml -f compose.prod.yaml config --images)"
    grep -q '^name: fogport$' <<<"$prod_cfg"
    [[ "$(grep -c 'image: fogport-php:8.3$' <<<"$prod_cfg")" -eq 2 ]] || {
        echo "Default prod app and migrate must share fogport-php:8.3" >&2
        exit 1
    }
    grep -qx 'fogport-php:8.3' <<<"$prod_images"

    smoke_dev_images="$(FOGPORT_DEV_IMAGE="$SMOKE_DEV_IMAGE" docker compose -p "$DEV_PROJECT" -f compose.yaml -f compose.dev.yaml config --images)"
    smoke_prod_images="$(FOGPORT_APP_IMAGE="$SMOKE_PROD_IMAGE" docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml config --images)"
    grep -qx "$SMOKE_DEV_IMAGE" <<<"$smoke_dev_images"
    grep -qx "$SMOKE_PROD_IMAGE" <<<"$smoke_prod_images"
    if grep -qE '^fogport-php:8\.3(-dev)?$' <<<"${smoke_dev_images}"$'\n'"${smoke_prod_images}"; then
        echo "Smoke config must not reference global fogport-php tags" >&2
        exit 1
    fi
)

echo "[2/5] Dev 空环境 + 空 vendor 卷 smoke（项目 ${DEV_PROJECT}，镜像 ${SMOKE_DEV_IMAGE}）..."
(
    export FOGPORT_DEV_IMAGE="$SMOKE_DEV_IMAGE"
    export APP_ENV=local
    export APP_DEBUG=true
    export APP_HTTP_PORT="$DEV_HTTP_PORT"
    export APP_WS_PORT="$DEV_WS_PORT"
    export DB_HOST=postgres
    export DB_PORT=5432
    export DB_DATABASE=fogport_smoke_dev
    export DB_USERNAME=fogport
    export DB_PASSWORD=smoke_dev_pg_pwd_1234567890
    export DB_HOST_PORT="$DEV_DB_PORT"
    export REDIS_HOST=redis
    export REDIS_PORT=6379
    export REDIS_PASSWORD=smoke_dev_redis_pwd_1234567890
    export REDIS_HOST_PORT="$DEV_REDIS_PORT"
    export JWT_ACCESS_SECRET=smoke-dev-jwt-secret-0123456789abcdef0123456789
    export SCOPED_TOKEN_SECRET=smoke-dev-scoped-secret-0123456789abcdef012345
    export IDENTITY_BAN_MARKER_SECRET=smoke-dev-ban-secret-0123456789abcdef012345678
    export SAFETY_FINGERPRINT_SECRET=smoke-dev-fp-secret-0123456789abcdef0123456789
    export PUSH_APP_KEY=smoke-dev-push-key
    export PUSH_APP_SECRET=smoke-dev-push-secret-0123456789abcdef0123456

    docker compose -p "$DEV_PROJECT" -f compose.yaml -f compose.dev.yaml up -d --build --wait
    docker compose -p "$DEV_PROJECT" -f compose.yaml -f compose.dev.yaml exec -T app test -x /app/vendor/bin/phpunit
    docker compose -p "$DEV_PROJECT" -f compose.yaml -f compose.dev.yaml exec -T app php webman migrate
    docker compose -p "$DEV_PROJECT" -f compose.yaml -f compose.dev.yaml exec -T app php webman seas:seed
    docker compose -p "$DEV_PROJECT" -f compose.yaml -f compose.dev.yaml exec -T app vendor/bin/phpunit --testsuite Unit
    wait_http_404 "http://127.0.0.1:${DEV_HTTP_PORT}/"
)
compose_down "$DEV_PROJECT" compose.dev.yaml

echo "[3/5] Prod 启动守卫失败阻止 migrate 与 app 启动（镜像 ${SMOKE_PROD_IMAGE}）..."
(
    export FOGPORT_APP_IMAGE="$SMOKE_PROD_IMAGE"
    export APP_ENV=production
    export APP_DEBUG=false
    export APP_HTTP_PORT="$PROD_HTTP_PORT"
    export APP_WS_PORT="$PROD_WS_PORT"
    export DB_HOST=postgres
    export DB_PORT=5432
    export DB_DATABASE=fogport_smoke_prod
    export DB_USERNAME=fogport
    export DB_PASSWORD=smoke_prod_pg_pwd_0123456789abcdef
    export REDIS_HOST=redis
    export REDIS_PORT=6379
    export REDIS_PASSWORD=smoke_prod_redis_pwd_0123456789abcdef
    export JWT_ACCESS_SECRET=smoke-prod-jwt-secret-0123456789abcdef012345678
    export SCOPED_TOKEN_SECRET=smoke-prod-scoped-secret-0123456789abcdef01234
    export IDENTITY_BAN_MARKER_SECRET=smoke-prod-ban-secret-0123456789abcdef01234567
    export SAFETY_FINGERPRINT_SECRET=smoke-prod-fp-secret-0123456789abcdef012345678
    export WS_ENABLED=true
    export PUSH_APP_KEY=smoke-prod-push-key
    export PUSH_APP_SECRET=too-short-secret

    if docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml up -d --build; then
        echo "Expected ProductionGuard failure in migrate to abort compose up" >&2
        exit 1
    fi
    migrate_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -aq migrate)"
    migrate_exit="$(docker inspect -f '{{.State.ExitCode}}' "$migrate_cid")"
    migrate_logs="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml logs --no-color migrate 2>&1 || true)"
    [[ "$migrate_exit" != "0" ]] || {
        echo "Expected migrate non-zero exit code on ProductionGuard failure, got $migrate_exit" >&2
        exit 1
    }
    grep -qE 'ProductionGuard|PUSH_APP_SECRET' <<<"$migrate_logs" || {
        echo "Expected ProductionGuard / PUSH_APP_SECRET error in migrate logs, got: $migrate_logs" >&2
        exit 1
    }
    running_services="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps --status running --services)"
    if grep -qx 'app' <<<"$running_services"; then
        echo "app must not start when migrate fails ProductionGuard" >&2
        exit 1
    fi
)
compose_down "$PROD_PROJECT" compose.prod.yaml

echo "[4/5] Prod 迁移失败阻止 app 启动（验证 SQL 报错退出）..."
(
    export FOGPORT_APP_IMAGE="$SMOKE_PROD_IMAGE"
    export APP_ENV=production
    export APP_DEBUG=false
    export APP_HTTP_PORT="$PROD_HTTP_PORT"
    export APP_WS_PORT="$PROD_WS_PORT"
    export DB_HOST=postgres
    export DB_PORT=5432
    export DB_DATABASE=fogport_smoke_prod
    export DB_USERNAME=fogport
    export DB_PASSWORD=smoke_prod_pg_pwd_0123456789abcdef
    export REDIS_HOST=redis
    export REDIS_PORT=6379
    export REDIS_PASSWORD=smoke_prod_redis_pwd_0123456789abcdef
    export JWT_ACCESS_SECRET=smoke-prod-jwt-secret-0123456789abcdef012345678
    export SCOPED_TOKEN_SECRET=smoke-prod-scoped-secret-0123456789abcdef01234
    export IDENTITY_BAN_MARKER_SECRET=smoke-prod-ban-secret-0123456789abcdef01234567
    export SAFETY_FINGERPRINT_SECRET=smoke-prod-fp-secret-0123456789abcdef012345678
    export WS_ENABLED=true
    export PUSH_APP_KEY=smoke-prod-push-key
    export PUSH_APP_SECRET=smoke-prod-push-secret-0123456789abcdef012345

    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml up -d --wait postgres
    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T postgres \
        psql -U "$DB_USERNAME" -d "$DB_DATABASE" -c 'CREATE TABLE users (id uuid PRIMARY KEY);' >/dev/null
    if docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml up -d --no-build; then
        echo "Expected SQL migration failure to abort compose up" >&2
        exit 1
    fi
    migrate_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -aq migrate)"
    migrate_exit="$(docker inspect -f '{{.State.ExitCode}}' "$migrate_cid")"
    migrate_logs="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml logs --no-color migrate 2>&1 || true)"
    [[ "$migrate_exit" != "0" ]] || {
        echo "Expected migrate non-zero exit code on SQL migration failure, got $migrate_exit" >&2
        exit 1
    }
    grep -qiE '42P07|already exists|relation "users"' <<<"$migrate_logs" || {
        echo "Expected duplicate table SQL error in migrate logs, got: $migrate_logs" >&2
        exit 1
    }
    running_services="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps --status running --services)"
    if grep -qx 'app' <<<"$running_services"; then
        echo "app must not start when database migration fails" >&2
        exit 1
    fi
)
compose_down "$PROD_PROJECT" compose.prod.yaml

echo "[5/5] Prod 完整启动、端口暴露、reload 预检、重建持久化与依赖恢复重连演练..."
(
    export FOGPORT_APP_IMAGE="$SMOKE_PROD_IMAGE"
    export APP_ENV=production
    export APP_DEBUG=false
    export APP_HTTP_PORT="$PROD_HTTP_PORT"
    export APP_WS_PORT="$PROD_WS_PORT"
    export DB_HOST=postgres
    export DB_PORT=5432
    export DB_DATABASE=fogport_smoke_prod
    export DB_USERNAME=fogport
    export DB_PASSWORD=smoke_prod_pg_pwd_0123456789abcdef
    export REDIS_HOST=redis
    export REDIS_PORT=6379
    export REDIS_PASSWORD=smoke_prod_redis_pwd_0123456789abcdef
    export JWT_ACCESS_SECRET=smoke-prod-jwt-secret-0123456789abcdef012345678
    export SCOPED_TOKEN_SECRET=smoke-prod-scoped-secret-0123456789abcdef01234
    export IDENTITY_BAN_MARKER_SECRET=smoke-prod-ban-secret-0123456789abcdef01234567
    export SAFETY_FINGERPRINT_SECRET=smoke-prod-fp-secret-0123456789abcdef012345678
    export WS_ENABLED=true
    export PUSH_APP_KEY=smoke-prod-push-key
    export PUSH_APP_SECRET=smoke-prod-push-secret-0123456789abcdef012345

    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml up -d --build --wait

    # prod 镜像不含 dev 依赖
    if docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T app test -e /app/vendor/bin/phpunit; then
        echo "Production image must not include phpunit" >&2
        exit 1
    fi

    pg_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -q postgres)"
    redis_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -q redis)"
    app_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -q app)"
    migrate_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -aq migrate)"

    [[ "$(docker inspect -f '{{.Image}}' "$app_cid")" == "$(docker inspect -f '{{.Image}}' "$migrate_cid")" ]] || {
        echo "Prod app and migrate must use identical image" >&2
        exit 1
    }
    for svc_cid in "$app_cid" "$pg_cid" "$redis_cid"; do
        [[ "$(docker inspect -f '{{.HostConfig.RestartPolicy.Name}}' "$svc_cid")" == "unless-stopped" ]] || {
            echo "Expected unless-stopped restart policy on $svc_cid" >&2
            exit 1
        }
    done
    [[ "$(docker inspect -f '{{.HostConfig.RestartPolicy.Name}}' "$migrate_cid")" == "no" ]] || {
        echo "Expected restart policy 'no' on migrate" >&2
        exit 1
    }

    assert_no_host_ports "$pg_cid" "postgres"
    assert_no_host_ports "$redis_cid" "redis"
    assert_loopback_port_only "$app_cid" "8787/tcp" "$PROD_HTTP_PORT"
    assert_loopback_port_only "$app_cid" "8788/tcp" "$PROD_WS_PORT"

    wait_http_404 "http://127.0.0.1:${PROD_HTTP_PORT}/"

    # reload 预检：弱配置拒绝，合法配置通过
    if docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T -e PUSH_APP_SECRET=short app php start.php reload >/dev/null 2>&1; then
        echo "reload preflight must fail on short PUSH_APP_SECRET" >&2
        exit 1
    fi
    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T app php start.php reload >/dev/null

    # 写入 PG 与 Redis 测试数据，随后重建 app 容器并验证数据卷仍在
    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml run --rm --no-deps migrate php webman seas:seed
    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T redis redis-cli SET fogport:smoke:persist alive >/dev/null

    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml up -d --no-deps --build --force-recreate --wait app
    wait_http_404 "http://127.0.0.1:${PROD_HTTP_PORT}/"

    seas_count="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T postgres \
        psql -U "$DB_USERNAME" -d "$DB_DATABASE" -tAc 'SELECT count(*) FROM seas WHERE id = 9001;')"
    if [[ "$seas_count" != "1" ]]; then
        echo "Expected seeded sea 9001 to persist after app recreate, got $seas_count" >&2
        exit 1
    fi
    redis_val="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml exec -T redis redis-cli GET fogport:smoke:persist)"
    if [[ "$redis_val" != "alive" ]]; then
        echo "Expected redis key to persist after app recreate, got $redis_val" >&2
        exit 1
    fi

    # 依赖恢复后应用重连演练（不重建 app）：
    # 1) 正常基准：真实 43 字符不存在 token 走过 Redis 限流与 PG 查询，返回 HTTP 401 + code 20004；
    # 2) 负对照：仅停 postgres（redis 保持在线），探针必须返回 HTTP 500 + code 10006（证明确实依赖 PG）；
    # 3) 恢复：拉起 postgres 并重启 redis，验证同 app 容器重新可用（HTTP 401 + code 20004）。
    recreated_app_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -q app)"
    before_raw="$(probe_refresh_pg_redis "http://127.0.0.1:${PROD_HTTP_PORT}/v1/auth/refresh")"
    read -r before_status before_code <<<"$(parse_probe_response "$before_raw")"
    [[ "$before_status" == "401" && "$before_code" == "20004" ]] || {
        echo "Expected pre-stop PG+Redis probe to return HTTP 401 code 20004, got status=$before_status code=$before_code raw=$before_raw" >&2
        exit 1
    }
    echo "  baseline probe: status=$before_status code=$before_code"

    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml stop postgres >/dev/null
    neg_raw="$(probe_refresh_pg_redis "http://127.0.0.1:${PROD_HTTP_PORT}/v1/auth/refresh")"
    read -r neg_status neg_code <<<"$(parse_probe_response "$neg_raw")"
    [[ "$neg_status" == "500" && "$neg_code" == "10006" ]] || {
        echo "Negative control failed: expected HTTP 500 code 10006 while postgres was stopped, got status=$neg_status code=$neg_code raw=$neg_raw" >&2
        exit 1
    }
    echo "  negative control (postgres stopped, redis up): status=$neg_status code=$neg_code"

    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml start postgres >/dev/null
    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml restart redis >/dev/null
    docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml up -d --no-recreate --wait postgres redis >/dev/null
    wait_pg_redis_reconnect "http://127.0.0.1:${PROD_HTTP_PORT}/v1/auth/refresh"
    after_reconnect_cid="$(docker compose -p "$PROD_PROJECT" -f compose.yaml -f compose.prod.yaml ps -q app)"
    [[ "$recreated_app_cid" == "$after_reconnect_cid" ]] || {
        echo "app container must not be recreated during dependency reconnect drill" >&2
        exit 1
    }
)

echo "Compose empty-env smoke PASSED."
