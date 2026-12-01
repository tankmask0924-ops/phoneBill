#!/usr/bin/env bash
# 更新号段库：把号段表 xlsx 复制进容器，先试运行看统计，确认后按号段覆盖写入 mobile_segments。
#
#   bash update-segments.sh [号段表.xlsx] [-y]
#
# - 不传文件时用脚本同目录下的 segments.xlsx；-y 跳过确认（试运行照样先跑）
# - 容器名默认 pb，不一样时用 CONTAINER=xxx bash update-segments.sh
# - 走的是 segment:import（App\Service\Mobile\SegmentImportService）：逐批覆盖，导入过程中表不会空；
#   文件里没有的号段保留不动；可重复执行；导完自动清号段缓存
# - 会改已有号段的省份 / 运营商，正式导入前先备份 mobile_segments 表
set -euo pipefail

CONTAINER="${CONTAINER:-pb}"
YES=0
FILE=""
for arg in "$@"; do
    case "$arg" in
        -y | --yes) YES=1 ;;
        -h | --help)
            sed -n '2,10p' "$0"
            exit 0
            ;;
        *) FILE="$arg" ;;
    esac
done
FILE="${FILE:-$(cd "$(dirname "$0")" && pwd)/segments.xlsx}"

if [[ ! -f "$FILE" ]]; then
    echo "找不到号段文件：$FILE" >&2
    exit 1
fi
if [[ "$(docker inspect -f '{{.State.Running}}' "$CONTAINER" 2>/dev/null)" != "true" ]]; then
    echo "容器 $CONTAINER 没在运行（容器名不是 pb 时用 CONTAINER=xxx 指定）" >&2
    exit 1
fi

TMP="/tmp/segments-import-$$.xlsx"
cleanup() { docker exec -u root "$CONTAINER" rm -f "$TMP" >/dev/null 2>&1 || true; }
trap cleanup EXIT

import() {
    # 过滤掉框架启动时的 DEBUG 日志和进度行；segment:import 失败时 pipefail + set -e 直接退出
    docker exec "$CONTAINER" php bin/hyperf.php segment:import "$TMP" "$@" 2>&1 | { grep -v -E '^\[DEBUG\]|已处理' || true; }
}

echo "号段文件：$FILE（$(du -h "$FILE" | cut -f1)）"
docker cp "$FILE" "$CONTAINER:$TMP"

echo
echo "== 试运行（不写库）=="
import --dry-run

if [[ $YES -ne 1 ]]; then
    echo
    read -r -p "确认按这个文件覆盖号段库？已备份 mobile_segments 再继续 [y/N] " answer
    if [[ ! "$answer" =~ ^[Yy]$ ]]; then
        echo "已取消，没有写库"
        exit 0
    fi
fi

echo
echo "== 正式导入 =="
import
echo
echo "完成，号段缓存已清"
