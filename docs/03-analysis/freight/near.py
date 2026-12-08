import json,csv,math,sys
J=json.load(open(sys.argv[1]))['elements']
P=list(csv.reader(open(sys.argv[2],encoding='utf-8-sig')))[1:]
def hv(a,b,c,d):
    R=6371;p=math.radians;x=math.sin(p(c-a)/2)**2+math.cos(p(a))*math.cos(p(c))*math.sin(p(d-b)/2)**2;return 2*R*math.asin(math.sqrt(x))
ics=[]
for j in J:
    t=j.get('tags',{});n=t.get('name','')
    if not n or 'JC' in n or '분기점' in n or 'Junction' in n: continue
    if j['lat']>38.65 and j['lon']<128: continue
    ics.append((j['lat'],j['lon'],n))
out=[]
for r in P:
    k,la,lo=r[0],float(r[1]),float(r[2])
    best=min(ics,key=lambda c:hv(la,lo,c[0],c[1]))
    out.append([k,la,lo,best[2],best[0],best[1],round(hv(la,lo,best[0],best[1]),1)])
json.dump(out,open(sys.argv[3],'w'),ensure_ascii=False)
far=[o for o in out if o[6]>8]
print(len(ics),'IC; regions',len(out),'; >8km:',len(far))
for o in sorted(out,key=lambda o:-o[6])[:45]: print(o[0],o[3],o[6])
