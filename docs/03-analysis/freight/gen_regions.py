import json,sys
R=json.load(open('data/ref.json'));M=json.load(open('data/matrix.json'))
keys=M['keys'];D=M['km'];n=len(keys)
tri=[]
for i in range(n):
    for j in range(i+1,n):
        a,b=D[i][j],D[j][i];tri.append(str(round((a+b)/2)))
def q(s): return "'"+s.replace("\\","\\\\").replace("'","\\'")+"'"
L=["<?php","declare(strict_types=1);","/**"," * 운반비 지역 목록(시·군 163곳 + 배편 지역)·기준 좌표·대체용 도로 거리 표 — 자동 생성 파일, 직접 고치지 않음.",
" * 지역 목록 = 케이토목 전국화물 운반단가 시·도 → 시·군 목록(2026-12-01 확인) + 제주·울릉·옹진(배편, 별도 문의).",
" * 기준 좌표(마스터님 결정 2026-12-08: 큰길/IC): 시·군청에서 5km 안 고속도로 나들목(IC)이 있으면 IC,",
" *   없으면 경기 화성에서 오는 길의 마지막 번호 도로(국도·지방도) 지점(큰길), 둘 다 없으면 시·군청.",
" *   출처: OpenStreetMap(© OpenStreetMap contributors, ODbL) — 나들목 = highway=motorway_junction, 큰길 = OSRM 경로.",
" * 대체용 거리 표: OSRM(OpenStreetMap 도로망) 두 지역 기준 좌표 사이 도로 거리(km, 양방향 평균, 반올림).",
" *   T map 화물차 경로를 부를 수 없을 때만 쓴다(T map 결과는 약관상 24시간 넘게 보관하지 않음 — app/freight.php).",
" * 만든 날: 2026-12-08 (스크립트: docs/03-analysis/freight/gen_regions.py 참고)"," */","",
"// [키 => [시·도, 화면 이름, 위도, 경도, 기준 종류(IC|큰길|시청), 기준 이름]]","const FREIGHT_REGIONS = ["]
for k in keys:
    v=R[k];sido,name=k.split(' ',1)
    L.append(f"    {q(k)} => [{q(sido)}, {q(name)}, {v['lat']:.6f}, {v['lon']:.6f}, {q(v['kind'])}, {q(v['name'].strip())}],")
L.append("];");L.append("")
L.append("// 배편이 필요한 지역(육로 거리로 계산하지 않음 → 운반비 별도 안내)")
L.append("const FREIGHT_SHIP_REGIONS = ['제주 제주시' => ['제주', '제주시'], '제주 서귀포시' => ['제주', '서귀포시'], '경북 울릉' => ['경북', '울릉'], '인천 옹진' => ['인천', '옹진']];")
L.append("")
L.append("// FREIGHT_REGIONS 순서 기준 위 삼각 거리(km): i<j 쌍을 (0,1),(0,2)…(1,2)… 순으로 쉼표 연결")
L.append("const FREIGHT_TABLE_KM = '"+','.join(tri)+"';")
open(sys.argv[1],'w').write('\n'.join(L)+'\n')
print(n,len(tri))
