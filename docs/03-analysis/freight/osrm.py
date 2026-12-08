import json,urllib.request,time
p=json.load(open('pts.json',encoding='utf-8'))
keys=list(p); n=len(keys)
D=[[None]*n for _ in range(n)]
B=50
blocks=[list(range(i,min(i+B,n))) for i in range(0,n,B)]
for si in blocks:
    for di in blocks:
        idx=sorted(set(si+di)); pos={k:j for j,k in enumerate(idx)}
        coords=';'.join(f'{p[keys[k]][1]:.6f},{p[keys[k]][0]:.6f}' for k in idx)
        u=f'https://router.project-osrm.org/table/v1/driving/{coords}?annotations=distance&sources='+';'.join(str(pos[k]) for k in si)+'&destinations='+';'.join(str(pos[k]) for k in di)
        for t in range(4):
            try:
                d=json.load(urllib.request.urlopen(urllib.request.Request(u,headers={'User-Agent':'freight-distance-research/1.0'}),timeout=60)); break
            except Exception as e:
                print('retry',e); time.sleep(3)
        for a,s in enumerate(si):
            for b,t2 in enumerate(di):
                v=d['distances'][a][b]; D[s][t2]=None if v is None else round(v/1000)
        time.sleep(1)
json.dump({'keys':keys,'km':D},open('matrix.json','w',encoding='utf-8'),ensure_ascii=False)
print('done',n, sum(1 for r in D for v in r if v is None))
