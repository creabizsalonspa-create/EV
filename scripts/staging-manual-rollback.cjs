#!/usr/bin/env node
'use strict';
// Recovery after an interrupted or superseded staging app release.
// Changes only private staging application/worker/scheduler after explicit operator approval.
// Never touches database/gateway volumes, migrations, hardware, payments or production.
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const { parseSnapshot, localDockerSnapshot } = require('./staging-runtime-gate.cjs');
const { ReleaseLockIntegrityError, verifyFormerTag, acquireLock, reviewIsolatedConfig, reviewEffectiveCompose, composeUp, verifyRunning, probePostDeploy } = require('./staging-release.cjs');
const privateEnv = require('./staging-env-integrity.cjs');
const composeIntegrity = require('./staging-compose-integrity.cjs');

const SHA=/^[a-f0-9]{40}$/;
const ID=/^sha256:[a-f0-9]{64}$/;
const REF=/^creabiz-ev-business:[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/;
const SERVICES=['application','worker','scheduler','database','gateway'];
// A journal is authorization evidence, not a bag of independent event names.
// Refuse impossible success, rollback, or recovery histories even when owner-only.
const NEXT=Object.freeze({
  PREPARED:['RELEASE_STARTED'],
  RELEASE_STARTED:['RELEASE_VERIFIED','RELEASE_UNCERTAIN_ROLLBACK_STARTED','MANUAL_ROLLBACK_STARTED'],
  RELEASE_VERIFIED:['MANUAL_ROLLBACK_STARTED'],
  RELEASE_UNCERTAIN_ROLLBACK_STARTED:['ROLLBACK_VERIFIED','OPERATOR_RECONCILIATION_REQUIRED','MANUAL_ROLLBACK_STARTED'],
  ROLLBACK_VERIFIED:[],
  OPERATOR_RECONCILIATION_REQUIRED:['MANUAL_ROLLBACK_STARTED'],
  MANUAL_ROLLBACK_STARTED:['MANUAL_ROLLBACK_VERIFIED','OPERATOR_RECONCILIATION_REQUIRED','MANUAL_ROLLBACK_STARTED'],
  MANUAL_ROLLBACK_VERIFIED:[]
});

function parseArgs(args) {
  if(args.length!==5 || args[0]!=='rollback' || args[1]!=='--journal' ||
    !args[2] || args[2].startsWith('--') || args[3]!=='--approval' || !args[4]) {
    throw Error('Usage: rollback --journal PRIVATE.jsonl --approval ROLLBACK_PRIVATE_STAGING_SHA12');
  }
  return {file:args[2],approval:args[4]};
}

function loadJournal(file) {
  const real=path.resolve(file);
  const st=fs.lstatSync(real), parent=fs.lstatSync(path.dirname(real));
  if(!st.isFile() || st.isSymbolicLink() || st.size===0 || st.size>128*1024 ||
    !parent.isDirectory() || parent.isSymbolicLink() ||
    (process.platform!=='win32' && ((st.mode&0o077)!==0 || (parent.mode&0o077)!==0))) {
    throw Error('Private staging release journal invalid');
  }
  const baseline=privateEnv.capture(real);
  const bytes=fs.readFileSync(real);
  if(bytes.length!==baseline.size || createHash('sha256').update(bytes).digest('hex')!==baseline.digest ||
     bytes.at(-1)!==10) throw Error('Private staging release journal changed during review');
  privateEnv.assertUnchanged(real,baseline);
  const lines=bytes.toString('utf8').trim().split('\n');
  if(lines.length<2 || lines.length>60)throw Error('Incomplete release journal');
  let events;
  try {events=lines.map(line=>JSON.parse(line));} catch {throw Error('Invalid release journal JSON');}
  if(events.some(x=>!x || typeof x!=='object' || typeof x.event!=='string')) throw Error('Invalid journal events');
  const prepared=events[0], p=prepared.plan;
  if(prepared.event!=='PREPARED' || !p || p.project!=='ev-staging' ||
     !SHA.test(p.source_sha) || !SHA.test(p.old_source_sha||'') ||
     !REF.test(p.old_ref) || !REF.test(p.candidate_ref) ||
     p.old_ref===p.candidate_ref || !ID.test(p.old_id) || !ID.test(p.candidate_id) ||
     p.old_id===p.candidate_id || p.database_and_gateway_unchanged!==true ||
     !p.protected_services || !/^[a-f0-9]{12,64}$/.test(p.protected_services.database||'') ||
     !/^[a-f0-9]{12,64}$/.test(p.protected_services.gateway||'') ||
     p.protected_services.database===p.protected_services.gateway ||
     p.automatic_migrations!==false || p.external_services_or_payments_invoked!==false ||
     JSON.stringify(p.roles)!==JSON.stringify(['application','worker','scheduler'])) {
    throw Error('Release provenance or non-destructive recovery constraints invalid');
  }
  // Every recoverable history starts a real release, then moves only through
  // states emitted by staging-release or a deliberate manual rollback.
  // In particular PREPARED->ROLLBACK_VERIFIED and standalone MANUAL_* success
  // must never authorize a potentially mutating recovery.
  for(let i=1;i<events.length;i++) {
    if(!NEXT[events[i-1].event]?.includes(events[i].event)) {
      throw Error('Impossible staging release/rollback journal transition');
    }
  }
  return {file:real,plan:p,events,baseline};
}
// Append only to the exact reviewed journal inode and bytes, never a replacement.
function appendReviewed(record,event,details={}) {
  privateEnv.assertUnchanged(record.file,record.baseline);
  const suffix=Buffer.from(JSON.stringify({event,at:new Date().toISOString(),...details})+'\n');
  if(record.baseline.size+suffix.length>128*1024 || record.events.length>=60)
    throw Error('Private staging release journal capacity exceeded');
  const fd=fs.openSync(record.file,fs.constants.O_RDWR|fs.constants.O_APPEND|
    fs.constants.O_NOFOLLOW|fs.constants.O_NONBLOCK);
  let digest;
  try {
    const before=fs.fstatSync(fd), b=record.baseline;
    if(!before.isFile() || before.nlink!==1 || (before.mode&0o077)!==0 ||
       before.dev!==b.dev || before.ino!==b.ino || before.size!==b.size)
      throw Error('Private staging release journal identity changed');
    const bytes=Buffer.alloc(b.size);
    let count=0;
    while(count<bytes.length) {
      const n=fs.readSync(fd,bytes,count,bytes.length-count,count);
      if(n===0)break;
      count+=n;
    }
    if(count!==b.size || createHash('sha256').update(bytes).digest('hex')!==b.digest)
      throw Error('Private staging release journal contents changed');
    privateEnv.assertUnchanged(record.file,b);
    if(fs.writeSync(fd,suffix)!==suffix.length)throw Error('Incomplete staging journal append');
    fs.fsyncSync(fd);
    digest=createHash('sha256').update(bytes).update(suffix).digest('hex');
  }finally{fs.closeSync(fd);}
  const after=privateEnv.capture(record.file);
  if(after.dev!==record.baseline.dev || after.ino!==record.baseline.ino ||
     after.ancestorDigest!==record.baseline.ancestorDigest ||
     after.size!==record.baseline.size+suffix.length || after.digest!==digest)
    throw Error('Private staging release journal changed after append');
  record.baseline=after;
  record.events.push({event});
}

function recoverySnapshot(rows,plan) {
  if(!Array.isArray(rows) || rows.length!==5) throw Error('Unexpected staging project inventory');
  const seen=new Set(), ids=new Set();
  for(const c of rows) {
    if(!c || c.Project!=='ev-staging' || !SERVICES.includes(c.Service) || seen.has(c.Service)) {
      throw Error('Staging project has unexpected or duplicate service');
    }
    seen.add(c.Service);
    if(typeof c.ID!=='string' || !/^[a-f0-9]{12,64}$/.test(c.ID) || ids.has(c.ID))
      throw Error('Missing or duplicate staging container identity');
    ids.add(c.ID);
    if(['database','gateway'].includes(c.Service) && c.ID!==plan.protected_services[c.Service]) {
      throw Error('A protected staging service was replaced after the original release');
    }
    if(['application','worker','scheduler'].includes(c.Service) &&
      ![plan.old_ref,plan.candidate_ref].includes(c.Image)) {
      throw Error('Another deployment owns the current application');
    }
    if(c.Service==='database' && (c.State!=='running' || c.Health!=='healthy')) {
      throw Error('Database unavailable for safe application rollback');
    }
    if(c.Service==='gateway' && c.State!=='running')throw Error('Gateway unavailable for staging rollback');
    const publishers=c.Publishers==null?[]:c.Publishers;
    if(!Array.isArray(publishers) || publishers.some(x=>!x ||
      !Number.isInteger(Number(x.PublishedPort)) || Number(x.PublishedPort)<0))
      throw Error('Invalid staging published-port evidence');
    const published=publishers.filter(x=>Number(x.PublishedPort)>0);
    if(c.Service==='gateway') {
      if(published.length!==1 || published[0].URL!=='127.0.0.1' ||
         Number(published[0].PublishedPort)!==8443 ||
         Number(published[0].TargetPort)!==443 || published[0].Protocol!=='tcp') {
        throw Error('Staging gateway is not loopback-only');
      }
    } else if(published.length) {
      throw Error('Private staging service is unexpectedly publicly bound');
    }
  }
  return true;
}

// An unhealthy or stopped application can be recoverable, but a matching
// Compose tag alone cannot prove that it belongs to this release. Inspect
// the immutable image and exact project/role labels before any replacement.
function verifyRecoveryOwnership(rows,plan,deps={}) {
  recoverySnapshot(rows,plan);
  const run=deps.run||execFileSync;
  const roles=['application','worker','scheduler'];
  const selected=roles.map(role=>rows.find(row=>row.Service===role));
  const inspected=JSON.parse(String(run('docker',['container','inspect',...selected.map(row=>row.ID)],{
    encoding:'utf8',timeout:10000,maxBuffer:1024*1024,
  })));
  if(!Array.isArray(inspected) || inspected.length!==roles.length ||
    inspected.some((ctr,i)=>{
      const row=selected[i];
      const expected=row.Image===plan.old_ref?plan.old_id:plan.candidate_id;
      return !ctr || typeof ctr.Id!=='string' || !/^[a-f0-9]{64}$/.test(ctr.Id) ||
        !ctr.Id.startsWith(row.ID) || ctr.Image!==expected ||
        ctr.Config?.Labels?.['com.docker.compose.project']!=='ev-staging' ||
        ctr.Config?.Labels?.['com.docker.compose.service']!==row.Service;
    })) throw Error('Current application container does not belong to reviewed release');
  if(new Set(inspected.map(ctr=>ctr.Id)).size!==roles.length)
    throw Error('Duplicate inspected recovery container');
  const after=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
  recoverySnapshot(after,plan);
  if(selected.some(row=>{
    const current=after.find(item=>item.Service===row.Service);
    return current.ID!==row.ID || current.Image!==row.Image;
  })) throw Error('Current recovery containers changed during image review');
  return true;
}

function rollback(config,deps={}) {
  const record=loadJournal(config.file);
  const p=record.plan;
  if(config.approval!=='ROLLBACK_PRIVATE_STAGING_'+p.source_sha.slice(0,12)) {
    throw Error('Explicit staging-only rollback approval missing');
  }
  // A recovery operation must not reactivate live partner, payment or charger wiring.
  // Capture the secret input before preflight; compare it at every mutation gate.
  const envFile=deps.envFile||path.resolve(__dirname,'../infra/staging/.env');
  const baseline=privateEnv.capture(envFile);
  const reviewedCompose=deps.composeFile||path.resolve(__dirname,'../infra/staging/compose.yaml');
  const composeBaseline=composeIntegrity.capture(reviewedCompose);
  reviewIsolatedConfig(envFile,deps);
  reviewEffectiveCompose(deps);
  privateEnv.assertUnchanged(envFile,baseline);
  composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
  const unlock=acquireLock(deps);
  try {
    unlock.assertOwned();
    privateEnv.assertUnchanged(record.file,record.baseline);
    const run=deps.run||execFileSync;
    const rows=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
    recoverySnapshot(rows,p);
    verifyFormerTag(p,deps);
    privateEnv.assertUnchanged(envFile,baseline);
    composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
    // A previously verified rollback still needs read-only confirmation of current state.
    if(['ROLLBACK_VERIFIED','MANUAL_ROLLBACK_VERIFIED'].includes(record.events.at(-1).event)) {
      verifyRunning(p.old_ref,p.old_id,deps);
      // Verify the originally observed database and gateway are still running.
      const current=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
      recoverySnapshot(current,p);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      probePostDeploy(p,deps);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      verifyRunning(p.old_ref,p.old_id,deps);
      recoverySnapshot(parseSnapshot(localDockerSnapshot(deps.env||process.env,run)),p);
      verifyFormerTag(p,deps);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      privateEnv.assertUnchanged(record.file,record.baseline);
      unlock.assertOwned();
      return {ok:true,changed:false};
    }
    // Preserve a fail-closed journal even if a concurrent operator retargeted the
    // former app tag. Never run an unreviewed image during recovery.
    verifyFormerTag(p,deps);
    privateEnv.assertUnchanged(envFile,baseline);
    composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
    // Do not replace a newer deployment that happens to reuse a known tag.
    verifyRecoveryOwnership(parseSnapshot(localDockerSnapshot(deps.env||process.env,run)),p,deps);
    privateEnv.assertUnchanged(envFile,baseline);
    composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
    // Reserve room for both the start and terminal records before mutation.
    if(record.events.length>58 || record.baseline.size>128*1024-1024)
      throw Error('Private staging release journal has insufficient recovery capacity');
    unlock.assertOwned();
    appendReviewed(record,'MANUAL_ROLLBACK_STARTED');
    try {
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      privateEnv.assertUnchanged(record.file,record.baseline);
      unlock.assertOwned();
      composeUp(p.old_ref.slice('creabiz-ev-business:'.length),deps);
      unlock.assertOwned();
      verifyRunning(p.old_ref,p.old_id,deps);
      const current=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
      recoverySnapshot(current,p);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      probePostDeploy(p,deps);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      verifyRunning(p.old_ref,p.old_id,deps);
      recoverySnapshot(parseSnapshot(localDockerSnapshot(deps.env||process.env,run)),p);
      verifyFormerTag(p,deps);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      unlock.assertOwned();
      appendReviewed(record,'MANUAL_ROLLBACK_VERIFIED',{private_http_routes_checked:true,production_accepted:false});
      return {ok:true,changed:true};
    } catch(error) {
      if(error instanceof ReleaseLockIntegrityError)throw error;
      unlock.assertOwned();
      // Lost provenance must not cause an append to an unreviewed replacement.
      try {appendReviewed(record,'OPERATOR_RECONCILIATION_REQUIRED',{production_accepted:false});} catch { /* operator must reconcile the original journal */ }
      return {ok:false,changed:true};
    }
  }finally{
    try {unlock();} catch {throw new ReleaseLockIntegrityError();}
  }
}
function main(args=process.argv.slice(2),deps={}) {
  try {
    const value=rollback(parseArgs(args),deps);
    process.stdout.write(value.ok?
      'PASS: prior staging application image verified after rollback. Database/gateway untouched; production acceptance NOT granted.\n':
      'FAIL: manual staging recovery needs operator reconciliation. Inspect private release journal.\n');
    return value.ok?0:3;
  }catch(error){
    if(error instanceof ReleaseLockIntegrityError){
      process.stderr.write('FAIL: staging recovery lock identity uncertain; operator reconciliation required. Inspect private journal before further action.\n');
      return 3;
    }
    process.stderr.write('FAIL: private staging manual rollback blocked by missing approval, unsafe state or provenance; no production action.\n');
    return 2;
  }
}
if(require.main===module)process.exitCode=main();
module.exports={parseArgs,loadJournal,recoverySnapshot,verifyRecoveryOwnership,rollback,main};
