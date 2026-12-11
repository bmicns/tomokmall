<?php
declare(strict_types=1);

return [
    'app_name' => '건축자재몰',
    'base_url' => 'https://tomokmall.dothome.co.kr',
    // 시크릿은 코드에 두지 않는다 — /app/.env (운영) 또는 .env.local (로컬)에서 주입.
    'openai' => [
        'api_key' => getenv('OPENAI_API_KEY') ?: '',
        // 모델(2026-12-10): gpt-4o·gpt-4o-mini 는 2027-01-14 OpenAI API 종료 → 권장 대체 gpt-6-luna. 되돌리기: /app/.env 에 OPENAI_MODEL=gpt-4o (종료일 전까지만)
        'model'   => getenv('OPENAI_MODEL') ?: 'gpt-6-luna',           // 두 AI 상담(rag_process)
        'effort'  => getenv('OPENAI_EFFORT') ?: 'low',                 // 상담 추론 단계(추론 모델만) — none 이면 답에 초안·반복이 섞임(시험 12-10)
        'compare_model' => getenv('OPENAI_COMPARE_MODEL') ?: 'gpt-6-luna',   // 견적서 사진(비교견적·사진 담기) 품목 읽기 — 추론 none(정확도 같음, 더 빠름)
        'compare_effort' => getenv('OPENAI_COMPARE_EFFORT') ?: 'none',
        // 테스트 전용: 로컬 목업 서버(http://127.0.0.1:…)만 허용 — 그 외 값은 무시하고 OpenAI 로 보낸다
        'chat_url' => preg_match('#^http://127\.0\.0\.1:\d+/#', (string) getenv('OPENAI_CHAT_URL')) ? (string) getenv('OPENAI_CHAT_URL') : 'https://api.openai.com/v1/chat/completions',
    ],
    'db' => [
        'host'    => getenv('DB_HOST') ?: 'localhost',
        'name'    => getenv('DB_NAME') ?: 'tomokmall',
        'user'    => getenv('DB_USER') ?: 'tomokmall',
        'pass'    => getenv('DB_PASS') ?: '',
        'charset' => 'utf8mb4',
    ],
];

