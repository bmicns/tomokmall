#!/usr/bin/env bash
# 모서리 가이드(12-09) 운영 되돌리기 — 마스터님 요청 2026-12-09
# 사용법:
#   bash scripts/radius-rollback.sh restore <작업번호…>   # 배포 후 48시간 안: 서버에 남은 배포 전 파일로 즉시 복구(추가 승인 없음)
#   bash scripts/radius-rollback.sh stage                 # 그 뒤: 지금 main 에서 모서리 커밋만 되돌린 파일을 배포 요청(관리자 승인 필요)
# 되돌리는 커밋: 모서리 가이드 적용 4개(다른 작업의 변경은 그대로 둠)
set -euo pipefail
cd "$(dirname "$0")/.."
COMMITS="947d9af 9916e8b bb2ce4a 557824d"   # 최신 → 예전 순
case "${1:-}" in
  restore)
    shift; [ $# -ge 1 ] || { echo "작업 번호를 적어 주세요(예: 3330 3331 3332)"; exit 1; }
    for op in "$@"; do ./scripts/tomok files restore --operation "$op"; done ;;
  stage)
    git fetch -q origin main
    WT=$(mktemp -d); git worktree add -q --detach "$WT" origin/main
    ( cd "$WT"
      for c in $COMMITS; do git revert --no-edit --no-commit "$c"; done
      FILES=$(git diff --name-only --cached HEAD)
      echo "되돌릴 파일 $(echo "$FILES" | wc -l)개"; echo "$FILES"
      for f in $(echo "$FILES" | grep '\.php$'); do php -l "$f" >/dev/null; done
      echo "→ 확인 후 작업 브랜치에 커밋·main 병합(승인) 뒤 scripts/tomok files stage 로 배포 요청" )
    echo "작업 폴더: $WT (확인 후 git worktree remove --force $WT)" ;;
  *) sed -n 2,6p "$0"; exit 1 ;;
esac
