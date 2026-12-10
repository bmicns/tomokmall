# AI 모델 바꾸기 — gpt-4o·gpt-4o-mini → gpt-6-luna (2026-12-10)

마스터님 요청(12-10): gpt-4o 가 비싸다 → 품질은 비슷하게, 가격은 gpt-4o-mini 수준으로. 비교 시험 뒤 "둘 다 보완 후 함께" 결정.

## 1. 왜 바꾸나
- OpenAI 공지(2026-10-14): `gpt-4o`·`gpt-4o-mini`·`gpt-4.1`·`gpt-4.1-mini` 스냅샷은 **2027-01-14 API 종료**, 권장 대체 `gpt-6-luna` (developers.openai.com/api/docs/deprecations).
- 가격(공식, 12-10 확인, 100만 토큰당): gpt-4o 입력 $2.50·캐시 $1.25·출력 $10 / gpt-4o-mini $0.15·$0.075·$0.60 / **gpt-6-luna 입력 $0.10·캐시 $0.01·캐시 쓰기(30분) $0.125·출력 $0.50**.
- 상담 한 턴(실측 프롬프트 약 11,700토큰 + 도구 결과): gpt-4o 약 45~90원 → gpt-6-luna 약 1~3원(시험 35턴 평균 0.6원 — 캐시가 살아 있을 때).

## 2. OpenAI 를 부르는 곳과 바뀐 점
| 기능 | 파일 | 이전 | 지금 |
|---|---|---|---|
| 기존 AI 상담·AI 빠른 상담 | `app/rag.php` `rag_process` → `rag_chat_call` | gpt-4o, Chat Completions | gpt-6-luna, **Responses API + 추론 low** |
| 비교견적 사진(CLOVA OCR 뒤) | `app/compare_quote.php` `cmp_llm_items` | gpt-4o-mini | gpt-6-luna, Chat Completions·추론 none |
| 예전 사진 담기(비교견적 끄면 쓰임) | `app/quick_photo.php` | gpt-4o(사진 입력) | gpt-6-luna(사진 입력)·추론 none |

- 설정: `app/config.php` `openai.model`·`effort`·`compare_model`·`compare_effort`. 운영 `/app/.env` 에 `OPENAI_MODEL`·`OPENAI_EFFORT`·`OPENAI_COMPARE_MODEL`·`OPENAI_COMPARE_EFFORT` 를 적으면 배포 없이 바뀐다(**되돌리기: `OPENAI_MODEL=gpt-4o`, `OPENAI_COMPARE_MODEL=gpt-4o-mini` — 2027-01-14 전까지만**).
- gpt-6-luna 는 추론 모델이라 gpt-4o 와 다른 점: `max_tokens` 대신 `max_completion_tokens`, 추론을 켜면 `temperature` 는 기본값만, **Chat Completions 에서는 도구 호출과 추론을 함께 쓸 수 없음**(OpenAI 400 "use /v1/responses or set reasoning_effort to 'none'").
- 그래서 상담은 요청·응답을 Chat Completions 모양으로 그대로 두고 `rag_chat_call` 안에서만 Responses API 모양으로 바꿔 보낸다(`rag_responses_payload`·`rag_responses_to_chat`, 순수 함수). 테스트 목업 주소(127.0.0.1)는 Chat Completions 그대로.

## 3. 시험 결과 (로컬 테스트 DB 11-23판, 실제 OpenAI·CLOVA 호출)
### 견적서 사진 — CLOVA OCR 뒤 품목 읽기 (사진 35장)
| | gpt-4o-mini | gpt-6-luna (none) | gpt-6-luna (low) |
|---|---|---|---|
| 합성 20장 126줄 — 품명·규격·수량 모두 일치 | 113 | 113 | 113 |
| 실제 사진 S01~S10 66줄 | 55 | 56 | 56 |
| 한 장 걸린 시간 | 4.2초 | 1.7초 | 2.1초 |
| 부가세 판단(12-09 시험 5장) | — | gpt-4o-mini 와 5장 모두 같음 | — |

→ 정확도 같음, 추론은 켜도 차이 없어 none.

### AI 상담 — 추론 none 의 문제와 해결
- 추론 none: 답 안에 초안과 고친 글을 이어 쓰는 일이 잦음(같은 질문을 말만 바꿔 두 번, 1건은 `[END] [PROMPT]` 글자). 35턴 중 8턴. 안내문(프롬프트)에 '한 번만 쓴다' 규칙을 넣어도 35턴 중 5턴.
- **Responses API + 추론 low: 35턴 중 0턴**(남은 2턴은 서버가 붙이는 유사 제품 안내 문장 중복 → `rag_similar_lead` 에서 고침). 평균 2.5초(none 2.9초).
- 고친 뒤 다시 시험: 기존 상담 27턴·빠른 상담 27턴 — 모델 반복 0, 빈 답 0, 평균 2.4~2.5초·최대 5.4초.
- 조건 추출 시험(`scripts/testdb/consult-conditions-live.php`, 고객 말 39개):

| | gpt-4o | gpt-6-luna none | gpt-6-luna low |
|---|---|---|---|
| 모델이 넘긴 검색 조건 일치 | 51/70 | 65/79 | 69/77 |
| 확인 질문 | 5/5 | 5/5 | 5/5 |
| 결과 확인 실패 | 10 | 9 | 9 |

  결과 확인 실패 9개는 세 경우 모두 같은 턴(시험 기대값·11-23 DB 탓으로 보임 — 모델 차이 아님).
- 그 밖에: OpenAI 안전 검사가 같은 요청을 드물게 막음(`pc_blocked`, 시험 161회 중 1회) → 한 번 더 보냄. 답 끝 `[END]`·`[PROMPT]` 뒤는 잘라 냄(`rag_model_text_clean`).

## 4. 그대로인 것 (모델과 무관 — 고치지 않음, 기록만)
- 대체품 안내: 모델의 '대신 … 보여 드립니다' 문장과 서버 안내 문장이 비슷하게 두 번 나오는 턴이 있음(gpt-4o 도 같음).
- '차량이 다니는 곳' 뒤 '20m 몇 개 필요해?' → 대형차용 제품이 과잉 등급으로 빠져 수량 안내가 안 됨(gpt-4o 도 같음).

## 5. 시험 자료
- 프로젝트 파일 `/mnt/project-files/model-test-1210/`: 사진 zip 3개, `AI상담-답변-비교-gpt4o-vs-luna.md`.
