// Research only; no live activation.
function simulate() {
  "use strict";
  const base={policy:"batch",income:1000,crewChance:52,enforcerChance:15,production:100,payout:35,flow:10,stockK:10,quadratic:false,morale:"absolute",threshold:70,turnoverBP:500,reinvestBP:2000,hireLimit:20};
  const scenarios=[
    ["stock-reserve-control",{policy:"stock"}],["projected-session",{policy:"session"}],["batch-refill",{}],
    ["batch-low-flow",{flow:5}],["batch-high-flow",{flow:25}],["batch-zero-flow",{flow:0}],
    ["batch-low-income",{income:500}],["batch-high-income",{income:2000}],["batch-extended-low-income",{income:250}],
    ["batch-low-production",{production:50}],["batch-high-production",{production:200}],
    ["batch-low-recruitment",{crewChance:25,enforcerChance:5}],["batch-high-recruitment",{crewChance:75,enforcerChance:30}],
    ["batch-proportional-morale",{morale:"proportional"}],["batch-quadratic-stock",{quadratic:true}],["batch-uncapped-reinvestment",{hireLimit:null}]
  ];
  const seedCount=64,slots=56,days=28,keys=["supplies","goods","beverages","equipment"],flows=keys.slice(0,3),prices={supplies:100,goods:1000,beverages:200,equipment:25000,e:100000},sell=300;
  const gates={shortageActionRateMax:.05,unmetDemandRateMax:.01,meanCrewMoraleMin:70,meanEnforcerMoraleMin:70,activeCasualMedianRatioMax:3,scoutProducerMedianRatioMax:2,medianGiniMax:.35,zeroCrewEndRateMax:.01};
  const sum=a=>a.reduce((x,y)=>x+y,0),assert=(x,m)=>{if(!x)throw Error(m);},pct=(a,q)=>a.slice().sort((x,y)=>x-y)[Math.floor((a.length-1)*q)],stats=a=>({p10:pct(a,.1),median:pct(a,.5),p90:pct(a,.9),max:Math.max(...a)});
  const rng=seed=>{let x=seed>>>0||1;return ()=>{x^=x<<13;x^=x>>>17;x^=x<<5;return (x>>>0)/4294967296;}};
  const map0=()=>Object.fromEntries(keys.map(k=>[k,0])),clamp=x=>Math.max(0,Math.min(100,x)),coverage=(x,n)=>n?Math.min(100,Math.floor(100*x/n)):100;
  const reserve=(s,c)=>({supplies:c.quadratic?s.c*s.c:s.c*c.stockK,goods:s.c,beverages:s.e,equipment:s.e});
  const morale=(s,c)=>({crew:Math.min(coverage(c.payout,35),coverage(s.supplies,reserve(s,c).supplies),coverage(s.goods,s.c)),enforcers:c.morale==="absolute"?clamp(100-Math.max(0,s.e-s.beverages)-Math.max(0,s.e-s.equipment)):Math.floor((coverage(s.beverages,s.e)+coverage(s.equipment,s.e))/2)});
  const worth=s=>s.cash+200000*s.c+75000*s.e+10*s.supplies+300*s.goods;
  const gini=a=>{const v=a.slice().sort((x,y)=>x-y),n=v.length,t=sum(v);return t?sum(v.map((x,i)=>(2*i+1-n)*x))/(n*t):0;};
  const profiles=["scout","scout","producer","producer","mixed-active","mixed-active","mixed-casual","mixed-casual"];
  function make(i){return {profile:profiles[i],cash:500000,c:1,e:1,supplies:10,goods:1,beverages:1,equipment:1,turns:200,carry:map0(),bought:map0(),used:map0(),demand:map0(),unmet:map0(),produced:0,sold:0,hired:0,recruitedC:0,recruitedE:0,leftC:0,leftE:0,earned:0,cost:0,sales:0,spent:0,discarded:0,actions:0,short:0,moraleC:0,moraleE:0,checks:0,unaffordable:0,purchaseEvents:0};}
  function check(s){
    for(const k of ["cash","c","e","turns",...keys])assert(Number.isSafeInteger(s[k])&&s[k]>=0,"state "+k);
    assert(s.turns<=200&&Number.isSafeInteger(worth(s)),"cap/overflow");
    assert(s.cash===500000+s.earned+s.sales-s.cost,"cash ledger");
    assert(s.c===1+s.recruitedC-s.leftC&&s.e===1+s.recruitedE+s.hired-s.leftE,"population ledger");
    for(const k of keys){const initial=k==="supplies"?10:1;assert(s[k]===initial+s.bought[k]+(k==="goods"?s.produced-s.sold:0)-s.used[k],"stock ledger "+k);assert(s.demand[k]===s.used[k]+s.unmet[k],"flow ledger");assert(s.carry[k]>=0&&s.carry[k]<100&&Number.isInteger(s.carry[k]),"carry");}
    s.checks++;
  }
  function targets(s,c,t){const r=reserve(s,c);for(const k of flows){const n=k==="beverages"?s.e:s.c;r[k]+=Math.floor((n*t*c.flow+s.carry[k])/100);}return r;}
  function buy(s,k,n){const q=Math.min(Math.max(0,n),Math.floor(s.cash/prices[k]));s.cash-=q*prices[k];s.cost+=q*prices[k];s[k]+=q;s.bought[k]+=q;}
  function replenish(s,c,horizon){const r=targets(s,c,horizon);for(const k of keys)buy(s,k,r[k]-s[k]);s.purchaseEvents++;s.unaffordable+=Number(keys.some(k=>s[k]<r[k]));}
  function startSession(s,c){
    // Only sell surplus beyond the full-session forecast for corrected policies; do not immediately rebuy it.
    const horizon=c.policy==="stock"?0:s.turns;
    const surplus=Math.max(0,s.goods-targets(s,c,horizon).goods);
    s.goods-=surplus;s.sold+=surplus;s.cash+=surplus*sell;s.sales+=surplus*sell;
    // Prioritize forecast essentials before discretionary hiring. Same policy for capped and uncapped cases.
    replenish(s,c,c.policy==="batch"?Math.min(30,s.turns):horizon);
    if(s.profile!=="scout"){
      const full=targets(s,c,horizon),futureCost=sum(keys.map(k=>Math.max(0,full[k]-s[k])*prices[k]));
      const budget=Math.floor(Math.max(0,s.cash-futureCost)*c.reinvestBP/10000);
      const unitCost=prices.e+prices.equipment+prices.beverages*(1+Math.ceil(horizon*c.flow/100));
      const n=Math.min(c.hireLimit===null?Number.MAX_SAFE_INTEGER:c.hireLimit,Math.floor(budget/unitCost));
      s.e+=n;s.hired+=n;s.cash-=n*prices.e;s.cost+=n*prices.e;buy(s,"equipment",n);buy(s,"beverages",n*(1+Math.ceil(horizon*c.flow/100)));
    }
    if(c.policy==="session")replenish(s,c,s.turns);
  }
  function consume(s,k,n,t,c){const a=n*t*c.flow+s.carry[k],d=Math.floor(a/100),u=Math.min(s[k],d);s.carry[k]=a%100;s[k]-=u;s.used[k]+=u;s.demand[k]+=d;s.unmet[k]+=d-u;return d-u;}
  function action(s,c,t,scout,random){
    assert(t>0&&t<=s.turns,"turn budget");
    if(c.policy==="batch")replenish(s,c,t);
    const C=s.c,E=s.e,H=morale(s,c),gross=C*t*c.income,net=gross-Math.floor(gross*c.payout/100);
    s.cash+=net;s.earned+=net;
    if(scout){for(let i=0;i<t;i++){if(random()<c.crewChance/100){s.c++;s.recruitedC++;}if(random()<c.enforcerChance/100){s.e++;s.recruitedE++;}}}
    else {const q=Math.floor(E*t*c.production*H.enforcers/10000);s.goods+=q;s.produced+=q;}
    const unmet=consume(s,"supplies",C,t,c)+consume(s,"goods",C,t,c)+consume(s,"beverages",E,t,c);
    const post=morale(s,c);s.moraleC+=post.crew;s.moraleE+=post.enforcers;s.short+=Number(unmet>0);s.actions++;s.turns-=t;s.spent+=t;check(s);
  }
  const leave=(n,h,c)=>Math.floor(n*c.turnoverBP*Math.max(0,c.threshold-h)/(10000*c.threshold));
  function round(c,seed){
    const ss=profiles.map((_,i)=>make(i)),random=ss.map((_,i)=>rng(Math.imul(seed+1,2654435761)^Math.imul((i>=6?i-2:i)+1,2246822519)));
    const history=[];
    for(let slot=0;slot<slots;slot++){
      for(let i=0;i<ss.length;i++){
        const s=ss[i];
        if(slot){const n=s.turns+144;s.discarded+=Math.max(0,n-200);s.turns=Math.min(200,n);}
        if(s.profile==="mixed-casual"&&slot%2){check(s);continue;}
        startSession(s,c);
        let b=0;
        while(s.turns){const t=Math.min(s.turns,30),scout=s.profile==="scout"?b%4!==3:s.profile==="producer"?b%4===0:b%2===0;action(s,c,t,scout,random[i]);b++;}
        const h=morale(s,c),dc=leave(s.c,h.crew,c),de=leave(s.e,h.enforcers,c);s.c-=dc;s.e-=de;s.leftC+=dc;s.leftE+=de;check(s);
      }
      if(slot%2)history.push(pct(ss.map(worth),.5));
    }
    for(const s of ss)assert(s.spent+s.discarded+s.turns===200+144*(slots-1),"turn ledger");
    return {ss,history,gini:gini(ss.map(worth))};
  }
  // Model-specific boundary checks independent of scenario runs.
  const unit=make(0);unit.cash=0;unit.cost=500000;replenish(unit,base,30);assert(unit.unaffordable===1&&unit.cash===0,"affordability");
  const flowUnit=make(0);assert(consume(flowUnit,"goods",1,30,base)===2&&flowUnit.goods===0,"shortage bound");
  const results=[];let totalActions=0,totalTurns=0,totalChecks=0;
  for(const [id,patch] of scenarios){
    const c={...base,...patch},rs=Array.from({length:seedCount},(_,i)=>round(c,i+1)),all=rs.flatMap(r=>r.ss),actions=sum(all.map(s=>s.actions)),turns=sum(all.map(s=>s.spent));
    const resource={};for(const k of flows){const d=sum(all.map(s=>s.demand[k])),u=sum(all.map(s=>s.unmet[k]));resource[k]={demand:d,unmet:u,rate:d?u/d:null};}
    const demand=sum(Object.values(resource).map(x=>x.demand)),unmet=sum(Object.values(resource).map(x=>x.unmet)),byProfile={};
    for(const name of new Set(profiles)){const a=all.filter(s=>s.profile===name);byProfile[name]={partialWorthCents:stats(a.map(worth)),cashCents:stats(a.map(s=>s.cash)),medianTurns:pct(a.map(s=>s.spent),.5),medianDepartures:pct(a.map(s=>s.leftC+s.leftE),.5),medianGoodsProduced:pct(a.map(s=>s.produced),.5)};}
    const v={id,parameters:c,partialWorthCents:stats(all.map(worth)),cashCents:stats(all.map(s=>s.cash)),medianRoundGini:pct(rs.map(r=>r.gini),.5),shortageActionRate:sum(all.map(s=>s.short))/actions,unmetDemandRate:demand?unmet/demand:null,meanCrewMorale:sum(all.map(s=>s.moraleC))/actions,meanEnforcerMorale:sum(all.map(s=>s.moraleE))/actions,zeroCrewEndRate:all.filter(s=>s.c===0).length/all.length,unaffordableReplenishmentRate:sum(all.map(s=>s.unaffordable))/sum(all.map(s=>s.purchaseEvents)),resource,byProfile,activeCasualMedianRatio:byProfile["mixed-active"].partialWorthCents.median/byProfile["mixed-casual"].partialWorthCents.median,scoutProducerMedianRatio:byProfile.scout.partialWorthCents.median/byProfile.producer.partialWorthCents.median,pairedActiveCasualRatios:stats(rs.flatMap(r=>[worth(r.ss[4])/worth(r.ss[6]),worth(r.ss[5])/worth(r.ss[7])])),medianDailyPartialWorthCents:Array.from({length:days},(_,i)=>pct(rs.map(r=>r.history[i]),.5)),actions,turns,stateChecks:sum(all.map(s=>s.checks))};
    v.screen={flowTestApplicable:demand>0,shortage:v.shortageActionRate<=gates.shortageActionRateMax,unmet:demand>0&&v.unmetDemandRate<=gates.unmetDemandRateMax,crewMorale:v.meanCrewMorale>=gates.meanCrewMoraleMin,enforcerMorale:v.meanEnforcerMorale>=gates.meanEnforcerMoraleMin,attendance:v.activeCasualMedianRatio<=gates.activeCasualMedianRatioMax,strategy:v.scoutProducerMedianRatio<=gates.scoutProducerMedianRatioMax&&v.scoutProducerMedianRatio>=1/gates.scoutProducerMedianRatioMax,gini:v.medianRoundGini<=gates.medianGiniMax,zeroCrew:v.zeroCrewEndRate<=gates.zeroCrewEndRateMax};
    v.screenPass=Object.values(v.screen).every(Boolean);results.push(v);totalActions+=actions;totalTurns+=turns;totalChecks+=v.stateChecks;
  }
  assert(JSON.stringify(round(base,1))===JSON.stringify(round(base,1)),"replay");
  assert(results.length===16&&results.every(r=>r.shortageActionRate>=0&&r.shortageActionRate<=1&&r.medianRoundGini>=0&&r.medianRoundGini<=1),"coverage/bounds");
  return {schemaVersion:1,milestone:"v0.0K.5.1",status:"research-only",liveActivation:false,seedCount,seeds:"1..64",days,slots,playersPerRound:8,rounds:seedCount*scenarios.length,playerRuns:seedCount*scenarios.length*8,totalActions,totalTurns,totalChecks,screeningTargets:gates,integrity:{stateAndCashLedger:true,populationLedger:true,stockLedger:true,demandLedger:true,turnLedger:true,affordabilityBoundary:true,shortageBoundary:true,deterministicReplay:true,coverageAndBounds:true},results};
}
process.stdout.write(JSON.stringify(simulate(),null,2)+'\n');
