import json,math,sys,urllib.request,time
N=json.load(open(sys.argv[1])); P={n[0]:n for n in N}
O=(37.1896888,126.8206138)
def hv(a,b,c,d):
    R=6371;p=math.radians;x=math.sin(p(c-a)/2)**2+math.cos(p(a))*math.cos(p(c))*math.sin(p(d-b)/2)**2;return 2*R*math.asin(math.sqrt(x))
res={}
for n in N:
    k,la,lo=n[0],n[1],n[2]
    if n[6]<=5 and '휴게소' not in n[3]: res[k]=dict(kind='IC',name=n[3],lat=n[4],lon=n[5],off=n[6]);continue
    u=f'https://router.project-osrm.org/route/v1/driving/{O[1]},{O[0]};{lo},{la}?steps=true&overview=false'
    for t in range(4):
        try: r=json.load(urllib.request.urlopen(u,timeout=40));break
        except Exception as e: time.sleep(3);r=None
    if not r: print('FAIL',k);continue
    steps=[s for l in r['routes'][0]['legs'] for s in l['steps']]
    # 마지막으로 번호 있는 도로(ref)를 달린 구간의 끝점
    pt=None
    for i,s in enumerate(steps):
        if s.get('ref') and i+1<len(steps):
            loc=steps[i+1]['maneuver']['location'];pt=(loc[1],loc[0],s['ref'],s.get('name',''))
    if pt and hv(la,lo,pt[0],pt[1])<=5: res[k]=dict(kind='큰길',name=(pt[3] or '')+' '+pt[2],lat=pt[0],lon=pt[1],off=round(hv(la,lo,pt[0],pt[1]),2))
    else: res[k]=dict(kind='시청',name='',lat=la,lon=lo,off=0)
    print(k,res[k],flush=True);time.sleep(1)
json.dump(res,open(sys.argv[2],'w'),ensure_ascii=False)
print('DONE',len(res))
