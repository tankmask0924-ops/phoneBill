#!/usr/bin/env bash
# 在服务器上更新号段库：先试运行看统计，确认后按号段覆盖写入 mobile_segments。
#
#   cd /项目目录 && bash update-segments.sh [号段表.xlsx] [-y]
#
# - 不传文件时用脚本同目录下的 segments.xlsx；-y 跳过确认（试运行照样先跑）
# - 项目目录：当前目录有 bin/hyperf.php 就用当前目录，否则用脚本所在 deploy/ 的上一级；也可以 PROJECT_DIR=/xxx 指定
# - PHP 默认用 PATH 里的 php，不是的话 PHP=/usr/local/php/bin/php 指定
# - 用 runtime/ 目录的属主（跑服务的用户）执行；用 root 跑时自动切过去，免得生成 root 的 runtime 文件
# - 走的是 segment:import（App\Service\Mobile\SegmentImportService）：逐批覆盖，导入过程中表不会空；
#   文件里没有的号段保留不动；可重复执行；导完自动清号段缓存
# - 会改已有号段的省份 / 运营商，正式导入前先备份 mobile_segments 表
set -euo pipefail

PHP="${PHP:-php}"
YES=0
FILE=""
for arg in "$@"; do
    case "$arg" in
        -y | --yes) YES=1 ;;
        -h | --help)
            sed -n '2,13p' "$0"
            exit 0
            ;;
        *) FILE="$arg" ;;
    esac
done
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
FILE="${FILE:-$SCRIPT_DIR/segments.xlsx}"

if [[ -z "${PROJECT_DIR:-}" ]]; then
    if [[ -f bin/hyperf.php ]]; then
        PROJECT_DIR="$(pwd)"
    else
        PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
    fi
fi
if [[ ! -f "$PROJECT_DIR/bin/hyperf.php" ]]; then
    echo "找不到项目目录（$PROJECT_DIR 下没有 bin/hyperf.php）：先 cd 到项目目录再执行，或用 PROJECT_DIR=/xxx 指定" >&2
    exit 1
fi
if [[ ! -f "$FILE" ]]; then
    echo "找不到号段文件：$FILE" >&2
    exit 1
fi
if ! command -v "$PHP" >/dev/null 2>&1; then
    echo "找不到 php（$PHP），用 PHP=/php 的完整路径 指定" >&2
    exit 1
fi
MISSING="$("$PHP" -r 'foreach (["zip", "xmlreader"] as $e) if (! extension_loaded($e)) echo $e, " ";')"
if [[ -n "$MISSING" ]]; then
    echo "PHP 缺少扩展：$MISSING（读 xlsx 要用）" >&2
    exit 1
fi

# 用跑服务的用户执行
OWNER="$(stat -c %U "$PROJECT_DIR/runtime" 2>/dev/null || stat -f %Su "$PROJECT_DIR/runtime")"
RUN=()
if [[ "$(id -un)" != "$OWNER" ]]; then
    if [[ "$(id -u)" -ne 0 ]]; then
        echo "runtime/ 的属主是 $OWNER，请用 $OWNER 或 root 执行（现在是 $(id -un)）" >&2
        exit 1
    fi
    if command -v runuser >/dev/null 2>&1; then
        RUN=(runuser -u "$OWNER" --)
    elif command -v sudo >/dev/null 2>&1; then
        RUN=(sudo -u "$OWNER")
    else
        echo "没有 runuser / sudo，切不到 $OWNER：请直接用 $OWNER 执行" >&2
        exit 1
    fi
fi

# 复制一份到临时文件，保证执行用户读得到
TMP="$(mktemp /tmp/segments-import-XXXXXX)"
mv "$TMP" "$TMP.xlsx"
TMP="$TMP.xlsx"
trap 'rm -f "$TMP"' EXIT
cp "$FILE" "$TMP"
chmod 644 "$TMP"

import() {
    # 过滤掉框架启动时的 DEBUG 日志和进度行；segment:import 失败时 pipefail + set -e 直接退出
    (cd "$PROJECT_DIR" && ${RUN[@]+"${RUN[@]}"} "$PHP" bin/hyperf.php segment:import "$TMP" "$@" 2>&1) | { grep -v -E '^\[DEBUG\]|已处理' || true; }
}

echo "项目目录：$PROJECT_DIR（以 $OWNER 执行）"
echo "号段文件：$FILE（$(du -h "$FILE" | cut -f1)）"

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
