// StreetsEmpire v0.0K.5 research-only experiment; no dependencies.
function experiment() {
  "use strict";
  // All units are fictional. These are synthetic economic tests, never a live ruleset.
  const baseline={income:1000,crewChance:52,enforcerChance:15,production:100,payout:35,flow:10,stockK:10,stockModel:"linear",moraleModel:"absolute",threshold:70,turnoverBP:500,reinvestBP:2000,hireLimit:20,start:"small",shock:false};
  const definitions=[
    ["baseline",{}],["low-income",{income:500}],["high-income",{income:2000}],
    ["low-recruitment",{crewChance:25,enforcerChance:5}],["high-recruitment",{crewChance:75,enforcerChance:30}],
    ["low-production",{production:50}],["high-production",{production:200}],
    ["stock-only",{flow:0}],["low-upkeep",{flow:5}],["high-upkeep",{flow:25}],
    ["proportional-morale",{moraleModel:"proportional"}],["quadratic-stock",{stockModel:"quadratic"}],
    ["high-turnover",{threshold:80,turnoverBP:1000}],["large-start",{start:"large"}],
    ["unlimited-reinvestment",{hireLimit:null}],["competition-shock",{shock:true}]
  ];
  const seeds=128, days=28, players=8, sessions=days*2, prices={supplies:100,goods:1000,beverages:200,equipment:25000,enforcers:100000,sellGoods:300};
  const assert=(ok,msg)=>{if(!ok)throw new Error(msg);};
  const clamp=(n,l,h)=>Math.min(h,Math.max(l,n));
  const sum=a=>a.reduce((s,x)=>s+x,0);
  const pct=(a,q)=>{const s=a.slice().sort((a,b)=>a-b);return s[Math.floor(q*(s.length-1))];};
  const stats=a=>({p10:pct(a,.1),median:pct(a,.5),p90:pct(a,.9),max:Math.max(...a)});
  const rng=seed=>{let s=seed>>>0||1;return ()=>{s^=s<<13;s^=s>>>17;s^=s<<5;return (s>>>0)/4294967296;};};
  const coverage=(stock,need)=>need===0?100:Math.min(100,Math.floor(100*stock/need));
  const eMorale=(s,c)=>c.moraleModel==="absolute"?clamp(100-Math.max(0,s.e-s.beverages)-Math.max(0,s.e-s.equipment),0,100):Math.floor((coverage(s.beverages,s.e)+coverage(s.equipment,s.e))/2);
  const target=(n,c)=>c.stockModel==="quadratic"?n*n:n*c.stockK;
  const cMorale=(s,c)=>Math.min(coverage(c.payout,35),coverage(s.supplies,target(s.c,c)),coverage(s.goods,s.c));
  const worth=s=>s.cash+200000*s.c+75000*s.e+10*s.supplies+300*s.goods; // Known subtotal; equipment and beverages omitted, not assigned zero worth.
  const gini=a=>{let t=sum(a);if(!t)return 0;let s=a.slice().sort((x,y)=>x-y);return sum(s.map((x,i)=>(2*(i+1)-s.length-1)*x))/(s.length*t);};
  const make=(i,c)=>({strategy:["scout","scout","producer","producer","mixed","mixed","casual","casual"][i],cash:500000,c:c.start==="large"?100:1,e:c.start==="large"?100:1,supplies:c.start==="large"?1000:10,goods:c.start==="large"?100:1,beverages:c.start==="large"?100:1,equipment:c.start==="large"?100:1,turns:200,carry:{supplies:0,goods:0,beverages:0},spent:0,discarded:0,short:0,actions:0,departures:0,earned:0,sold:0,spentCash:0,transfers:0,initialCash:500000,zeroCrewSessions:0});
  function buy(s,k,n){
    const q=Math.min(Math.max(0,n),Math.floor(s.cash/prices[k]));
    s.cash-=q*prices[k];s.spentCash+=q*prices[k];s[k]+=q;
  }
  function checkState(s){
    for(const k of ["cash","c","e","supplies","goods","beverages","equipment","turns"])assert(Number.isSafeInteger(s[k])&&s[k]>=0,"invalid "+k);
    assert(s.turns<=200,"turn cap");assert(s.cash===s.initialCash+s.earned+s.sold-s.spentCash+s.transfers,"cash ledger mismatch");
    for(const k of Object.keys(s.carry))assert(s.carry[k]>=0&&s.carry[k]<100&&Number.isInteger(s.carry[k]),"carry");
    assert(Number.isSafeInteger(worth(s)),"unsafe subtotal");
  }
  function supply(s,c) {
    buy(s,"supplies",target(s.c,c)-s.supplies);buy(s,"goods",s.c-s.goods);buy(s,"beverages",s.e-s.beverages);buy(s,"equipment",s.e-s.equipment);
    // Sell only surplus above the present reserve, then reinvest a bounded budget.
    const sale=Math.max(0,s.goods-s.c);
    s.goods-=sale;s.cash+=sale*prices.sellGoods;s.sold+=sale*prices.sellGoods;
    if(s.strategy==="producer"||s.strategy==="mixed"){
      const budget=Math.floor(s.cash*c.reinvestBP/10000);
      const limit=c.hireLimit===null?Number.MAX_SAFE_INTEGER:c.hireLimit;
      const hire=Math.min(limit,Math.floor(budget/(prices.enforcers+prices.equipment+prices.beverages)));
      s.e+=hire;s.equipment+=hire;s.beverages+=hire;
      const cost=hire*(prices.enforcers+prices.equipment+prices.beverages);s.cash-=cost;s.spentCash+=cost;
    }
  }
  function use(s,k,n,t,q){
    let a=n*t*q+s.carry[k],d=Math.floor(a/100),u=Math.min(s[k],d);s.carry[k]=a%100;s[k]-=u;assert(u<=d&&s[k]>=0,"stock flow");return d-u;
  }
  function turnAction(s,c,t,scout,rand){
    assert(t>0&&t<=s.turns,"bad action budget");
    const preC=s.c,preE=s.e,preH=eMorale(s,c);
    const gross=preC*t*c.income,share=Math.floor(gross*c.payout/100),net=gross-share;
    s.cash+=net;s.earned+=net;
    if(scout){
      for(let i=0;i<t;i++){if(rand()<c.crewChance/100)s.c++;if(rand()<c.enforcerChance/100)s.e++;}
    }else s.goods+=Math.floor(preE*t*c.production*preH/10000);
    const shortage=use(s,"supplies",preC,t,c.flow)+use(s,"goods",preC,t,c.flow)+use(s,"beverages",preE,t,c.flow);
    s.short+=Number(shortage>0);s.actions++;s.turns-=t;s.spent+=t;checkState(s);
  }
  function departure(n,h,c){return Math.floor(n*c.turnoverBP*Math.max(0,c.threshold-h)/(10000*c.threshold));}
  function oneRound(c,seed){
    const ss=Array.from({length:players},(_,i)=>make(i,c));
    const random=ss.map((_,i)=>rng(Math.imul(seed+1,2654435761)^Math.imul(i+1,2246822519)));
    let history=[],shockTotal=0;
    for(let slot=0;slot<sessions;slot++){
      for(let i=0;i<players;i++){
        let s=ss[i];
        if(slot){let next=s.turns+144;s.discarded+=Math.max(0,next-200);s.turns=Math.min(200,next);}
        if(s.strategy==="casual"&&slot%2===1){checkState(s);continue;}
        supply(s,c);
        let batch=0;
        while(s.turns>0){
          const t=Math.min(30,s.turns);
          const scout=s.strategy==="scout"?batch%4!==3:s.strategy==="producer"?batch%4===0:batch%2===0;
          turnAction(s,c,t,scout,random[i]);batch++;
        }
        const dc=departure(s.c,cMorale(s,c),c),de=departure(s.e,eMorale(s,c),c);
        s.c-=dc;s.e-=de;s.departures+=dc+de;
        s.zeroCrewSessions+=Number(s.c===0);
        checkState(s);
      }
      // Exogenous, symmetric, capped cash stress only. Not an encounter/eligibility/outcome formula.
      if(c.shock&&slot%14===13){
        const a=ss[(slot/14|0)%players],b=ss[((slot/14|0)+1)%players];
        const amount=Math.min(a.cash,b.cash,1000000);
        const donor=seed%2?a:b,recipient=donor===a?b:a;
        const before=a.cash+b.cash;
        donor.cash-=amount;donor.transfers-=amount;recipient.cash+=amount;recipient.transfers+=amount;
        assert(a.cash+b.cash===before,"transfer conservation");shockTotal+=amount;
      }
      if(slot%2===1){for(const s of ss)checkState(s);history.push(pct(ss.map(worth),.5));}
    }
    for(const s of ss){checkState(s);assert(s.spent+s.discarded+s.turns===200+144*(sessions-1),"turn ledger");}
    assert(sum(ss.map(s=>s.transfers))===0,"round transfer ledger");
    return {ss,history,shockTotal,gini:gini(ss.map(worth)),turns:sum(ss.map(s=>s.spent)),actions:sum(ss.map(s=>s.actions))};
  }
  const results=[];
  let totalTurns=0,totalActions=0,totalPlayers=0;
  for(const [id,overrides] of definitions){
    const c={...baseline,...overrides},rounds=[];
    for(let seed=1;seed<=seeds;seed++){rounds.push(oneRound(c,seed));}
    const all=rounds.flatMap(r=>r.ss),worths=all.map(worth);
    const strat={};for(const key of ["scout","producer","mixed","casual"]){const v=all.filter(s=>s.strategy===key);strat[key]={partialWorthCents:stats(v.map(worth)),cashCents:stats(v.map(s=>s.cash)),crew:stats(v.map(s=>s.c)),enforcers:stats(v.map(s=>s.e)),medianTurns:pct(v.map(s=>s.spent),.5),medianDepartures:pct(v.map(s=>s.departures),.5)};}
    const actions=sum(rounds.map(r=>r.actions)),turns=sum(rounds.map(r=>r.turns));
    totalTurns+=turns;totalActions+=actions;totalPlayers+=all.length;
    results.push({id,parameters:c,rounds:seeds,playerRuns:all.length,partialWorthCents:stats(worths),cashCents:stats(all.map(s=>s.cash)),crew:stats(all.map(s=>s.c)),enforcers:stats(all.map(s=>s.e)),medianRoundGini:pct(rounds.map(r=>r.gini),.5),shortageActionRate:sum(all.map(s=>s.short))/actions,zeroCrewAtEndRate:all.filter(s=>s.c===0).length/all.length,medianDepartures:pct(all.map(s=>s.departures),.5),medianDiscardedTurns:pct(all.map(s=>s.discarded),.5),medianDayPartialWorthCents:Array.from({length:days},(_,i)=>pct(rounds.map(r=>r.history[i]),.5)),strategy:strat,actions,turns,shockCents:sum(rounds.map(r=>r.shockTotal))});
  }
  const a=oneRound(baseline,1),b=oneRound(baseline,1);
  assert(JSON.stringify(a)===JSON.stringify(b),"determinism");
  assert(results.length===16&&totalPlayers===16384,"coverage");
  assert(results.every(r=>r.shortageActionRate>=0&&r.shortageActionRate<=1&&r.medianRoundGini>=0&&r.medianRoundGini<=1),"metric bounds");
  const initialSmallWorth=worth(make(0,baseline)),initialLargeWorth=worth(make(0,{...baseline,start:"large"}));
  return {schemaVersion:1,status:"research-only",liveActivation:false,days,seeds:"1..128 per scenario",playersPerRound:players,sessionSlots:sessions,rounds:definitions.length*seeds,playerRuns:totalPlayers,turns:totalTurns,actions:totalActions,initialSmallWorth,initialLargeWorth,checks:{deterministicReplay:true,cashLedger:true,turnLedger:true,nonnegativeStocks:true,stockCarry:true,transferConservation:true,safeIntegerState:true,metricBounds:true,scenarioCoverage:true},results};
}
process.stdout.write(JSON.stringify(experiment(),null,2)+'\n');
