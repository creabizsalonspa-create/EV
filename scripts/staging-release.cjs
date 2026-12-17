#!/usr/bin/env node
'use strict';

// Explicit staging-only application release. Never targets production, database, gateway,
// persistent volumes, migrations, physical chargers, payments or external partner networks.
// An operator must separately authorize execution after backup/CI checks.
const fs = require('node:fs');
const {createHash}=require('node:crypto');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { parseSnapshot, checkSnapshot, localDockerSnapshot } = require('./staging-runtime-gate.cjs');
const { getCurrentHead } = require('./staging-acceptance.cjs');
const privateEnv = require('./staging-env-integrity.cjs');
const composeIntegrity = require('./staging-compose-integrity.cjs');
const {ancestorSnapshot,assertAncestorsUnchanged} = require('./staging-path-integrity.cjs');

const PROJECT = 'ev-staging';
const ROLES = ['application', 'worker', 'scheduler'];
const SOURCE = 'https://github.com/creabizsalonspa-create/EV';
const SHA = /^[0-9a-f]{40}$/;
const ID = /^sha256:[0-9a-f]{64}$/;
const TAG = /^[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/;
const TIMEOUT = 120000;
const composePath = path.resolve(__dirname, '../infra/staging/compose.yaml');
const envPath = path.resolve(__dirname, '../infra/staging/.env');

class ReleaseLockIntegrityError extends Error {
  constructor() {
    super('Staging release lock identity uncertain; operator reconciliation required');
    this.name='ReleaseLockIntegrityError';
  }
}

function parseArgs(args) {
  if (!Array.isArray(args) || !['plan', 'apply'].includes(args[0])) throw Error('Expected plan or apply');
  const mode = args[0];
  const pairs = Object.create(null);
  const keys = ['--candidate-tag', '--source-sha', '--journal', '--approval'];
  for (let i = 1; i < args.length; i += 2) {
    if (!keys.includes(args[i]) || Object.hasOwn(pairs, args[i]) ||
        !args[i+1] || args[i+1].startsWith('--')) throw Error('Unrecognized or repeated release argument');
    pairs[args[i]] = args[i+1];
  }
  if (Object.keys(pairs).some(k => !keys.includes(k)) ||
      typeof pairs['--candidate-tag'] !== 'string' || !TAG.test(pairs['--candidate-tag']) ||
      !SHA.test(pairs['--source-sha'])) throw Error('Invalid release image tag or exact source SHA');
  if (mode === 'plan' && (pairs['--approval'] || pairs['--journal'])) throw Error('Plan may not accept mutation flags');
  if (mode === 'apply') {
    if (pairs['--approval'] !== 'APPLY_PRIVATE_STAGING_' + pairs['--source-sha'].slice(0,12) ||
        !pairs['--journal']) throw Error('Explicit release approval and private new journal required');
  }
  return {mode,tag:pairs['--candidate-tag'],sha:pairs['--source-sha'],journal:pairs['--journal']};
}

function assertLocalSafety(envFile, env) {
  for (const name of ['DOCKER_HOST','DOCKER_TLS_VERIFY','DOCKER_CERT_PATH']) {
    if (env[name]) throw Error('Remote Docker endpoints forbidden');
  }
  if (env.DOCKER_CONTEXT && env.DOCKER_CONTEXT !== 'default') throw Error('Nondefault Docker context forbidden');
  const st = fs.lstatSync(envFile);
  if (!st.isFile() || st.isSymbolicLink() || st.size < 20 || st.size > 128 * 1024 ||
      (process.platform !== 'win32' && (st.mode & 0o077) !== 0)) {
    throw Error('Private staging .env is missing or readable by other users');
  }
}

function inspectImage(imageName, run = execFileSync) {
  const text = String(run('docker',['image','inspect',imageName],{
    encoding:'utf8',timeout:10000,maxBuffer:1024*1024,
  }));
  const items = JSON.parse(text);
  if (!Array.isArray(items) || items.length !== 1 || !ID.test(items[0].Id) ||
      !Array.isArray(items[0].RepoTags) || !items[0].RepoTags.includes(imageName)) {
    throw Error('Image tag and immutable local image ID did not resolve');
  }
  return items[0];
}

function reviewIsolatedConfig(envFile, deps={}) {
  // Require Agent 10's canonical offline config gate from PR #62.
  // Never deploy a candidate when DB_URL, live PSP, OCPP or OCPI flags could escape staging.
  const gate=deps.preflight || (() => {
    const file=path.resolve(__dirname,'staging-preflight.cjs');
    if (!fs.existsSync(file)) throw Error('Mandatory isolated staging preflight is not integrated');
    return require(file).reviewFile;
  })();
  const report=gate(envFile);
  if(!report || report.ok!==true) throw Error('Staging environment failed isolated preflight');
}
function reviewEffectiveCompose(deps={}) {
  if (typeof deps.effectiveConfig==='function') {
    if (deps.effectiveConfig()!==true) throw Error('Effective staging Compose security rejected');
    return;
  }
  const {liveConfig,runReview}=require('./staging-effective-config.cjs');
  const checker=require('./staging-preflight.cjs').checkValues;
  runReview(liveConfig(deps.run||execFileSync,deps.env||process.env),checker);
}
function verifyCheckoutSource(config,deps={}) {
  const head=(deps.getHead||getCurrentHead)();
  if(head!==config.sha)throw Error('Staging candidate source is not the clean checked-out Git revision');
  return true;
}

function inspectPlan(config, deps = {}) {
  // A self-declared Docker OCI source label is not enough to authorize a
  // release from an unrelated local Git source or dirty tracked checkout.
  verifyCheckoutSource(config,deps);
  const run = deps.run || execFileSync, env = deps.env || process.env;
  const dotenv = deps.envFile || envPath;
  const baseline=deps.stagingEnvSnapshot||privateEnv.capture(dotenv);
  const reviewedCompose=deps.composeFile||composePath;
  const composeBaseline=deps.stagingComposeSnapshot||composeIntegrity.capture(reviewedCompose);
  assertLocalSafety(dotenv,env);
  reviewIsolatedConfig(dotenv,deps);
  reviewEffectiveCompose(deps);
  privateEnv.assertUnchanged(dotenv,baseline);
  composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
  const before = parseSnapshot(localDockerSnapshot(env,run));
  const current = checkSnapshot(before);
  if (!current.ok) throw Error('Staging health or private port gate failed');
  const imageRefs = ROLES.map(service=>before.find(row=>row.Service===service)?.Image);
  const oldRef=imageRefs[0];
  if (imageRefs.some(ref=>ref!==oldRef) || !/^creabiz-ev-business:[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}$/.test(oldRef||'')) {
    throw Error('Current running image tag invalid or inconsistent');
  }
  const candidateRef='creabiz-ev-business:'+config.tag;
  if (candidateRef===oldRef) throw Error('Candidate must differ from running release tag');
  const currentImage=inspectImage(oldRef,run);
  // Rollback is a release operation too: preserve *both* immutable image ID
  // and the reviewed source revision of the original deployment.
  const formerLabels=currentImage.Config?.Labels||{};
  const oldSourceSha=formerLabels['org.opencontainers.image.revision'];
  if(!SHA.test(oldSourceSha||'') ||
     formerLabels['org.opencontainers.image.source']!==SOURCE ||
     formerLabels['com.creabiz.ev.staging.review']!=='true'){
    throw Error('Existing release lacks verifiable staging image source metadata');
  }
  const candidateImage=inspectImage(candidateRef,run);
  if (currentImage.Id===candidateImage.Id) throw Error('Candidate image ID equals old deployment');
  const labels=candidateImage.Config?.Labels||{};
  if (labels['org.opencontainers.image.revision']!==config.sha ||
      labels['org.opencontainers.image.source']!==SOURCE ||
      labels['com.creabiz.ev.staging.review']!=='true') {
    throw Error('Candidate image does not carry expected staging Git revision and review labels');
  }
  const protectedServices={};
  for(const service of ['database','gateway']) {
    const id=before.find(row=>row.Service===service)?.ID;
    if(typeof id!=='string'||!/^[a-f0-9]{12,64}$/.test(id)) {
      throw Error('Protected staging service identity unavailable');
    }
    protectedServices[service]=id;
  }
  if(protectedServices.database===protectedServices.gateway)throw Error('Protected service identity collision');
  // A local tag may already have moved while the three old containers still
  // run the original immutable image. Such a tag cannot safely be rollback.
  const originalRoleIds=Object.fromEntries(ROLES.map(role=>
    [role,before.find(row=>row.Service===role)?.ID]));
  verifyRunning(oldRef,currentImage.Id,{...deps,expectedRoleIds:originalRoleIds});
  privateEnv.assertUnchanged(dotenv,baseline);
  composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
  return { project:PROJECT, source_sha:config.sha, old_ref:oldRef,
    old_id:currentImage.Id, old_source_sha:oldSourceSha,
    candidate_ref:candidateRef, candidate_id:candidateImage.Id,
    roles:ROLES, original_role_ids:originalRoleIds, protected_services:protectedServices,
    database_and_gateway_unchanged:true, automatic_migrations:false,
    external_services_or_payments_invoked:false };
}

function outputJournal(file) {
  const target=path.resolve(file);
  const parent=fs.lstatSync(path.dirname(target));
  if (!parent.isDirectory() || parent.isSymbolicLink() ||
      (process.platform!=='win32' && (parent.mode & 0o077)!==0) ||
      !/^[A-Za-z0-9_.-]+\.jsonl$/.test(path.basename(target)) || fs.existsSync(target)) {
    throw Error('Journal must be a new private JSONL file within an owner-only directory');
  }
  return target;
}

class ReleaseJournalIntegrityError extends Error {
  constructor() {
    super('Staging release journal identity uncertain; operator reconciliation required');
    this.name='ReleaseJournalIntegrityError';
  }
}
function createReviewedJournal(file,plan) {
  const target=outputJournal(file);
  const ancestors=ancestorSnapshot(target);
  const bytes=Buffer.from(JSON.stringify({event:'PREPARED',at:new Date().toISOString(),plan})+'\n');
  const fd=fs.openSync(target,'wx',0o600);
  let original;
  try {
    original=fs.fstatSync(fd);
    if(!original.isFile() || original.nlink!==1 || (original.mode&0o077)!==0 ||
      fs.writeSync(fd,bytes)!==bytes.length) throw new ReleaseJournalIntegrityError();
    fs.fsyncSync(fd);
    assertAncestorsUnchanged(ancestors);
  }finally{fs.closeSync(fd);}
  const baseline=privateEnv.capture(target);
  if(baseline.dev!==original.dev || baseline.ino!==original.ino ||
    baseline.size!==bytes.length || baseline.digest!==createHash('sha256').update(bytes).digest('hex'))
    throw new ReleaseJournalIntegrityError();
  return {file:target,baseline,ancestors};
}
function assertJournal(record) {
  try {
    assertAncestorsUnchanged(record.ancestors);
    privateEnv.assertUnchanged(record.file,record.baseline);
  }catch{throw new ReleaseJournalIntegrityError();}
}
function appendReleaseJournal(record,event,details={}) {
  try {
    assertJournal(record);
    const b=record.baseline;
    const suffix=Buffer.from(JSON.stringify({event,at:new Date().toISOString(),...details})+'\n');
    if(b.size+suffix.length>128*1024)throw new ReleaseJournalIntegrityError();
    const fd=fs.openSync(record.file,fs.constants.O_RDWR|fs.constants.O_APPEND|
      fs.constants.O_NOFOLLOW|fs.constants.O_NONBLOCK);
    let digest;
    try {
      const st=fs.fstatSync(fd);
      if(!st.isFile() || st.nlink!==1 || (st.mode&0o077)!==0 ||
        st.dev!==b.dev || st.ino!==b.ino || st.size!==b.size)throw new ReleaseJournalIntegrityError();
      const bytes=Buffer.alloc(b.size);
      let count=0;
      while(count<bytes.length){
        const n=fs.readSync(fd,bytes,count,bytes.length-count,count);
        if(n===0)break;
        count+=n;
      }
      if(count!==b.size || createHash('sha256').update(bytes).digest('hex')!==b.digest)
        throw new ReleaseJournalIntegrityError();
      assertJournal(record);
      if(fs.writeSync(fd,suffix)!==suffix.length)throw new ReleaseJournalIntegrityError();
      fs.fsyncSync(fd);
      digest=createHash('sha256').update(bytes).update(suffix).digest('hex');
    }finally{fs.closeSync(fd);}
    const after=privateEnv.capture(record.file);
    if(after.dev!==b.dev || after.ino!==b.ino || after.ancestorDigest!==b.ancestorDigest ||
      after.size!==b.size+suffix.length || after.digest!==digest)throw new ReleaseJournalIntegrityError();
    record.baseline=after;
  }catch{throw new ReleaseJournalIntegrityError();}
}
// Retain fixture helpers for existing synthetic journal construction.
// Actual release authorization exclusively uses the reviewed record above.
function createJournal(file,plan) {return createReviewedJournal(file,plan).file;}
function journal(file,event,details={}) {
  const record={file:path.resolve(file),ancestors:ancestorSnapshot(path.resolve(file)),
    baseline:privateEnv.capture(path.resolve(file))};
  appendReleaseJournal(record,event,details);
}

function composeUp(tag, deps={}) {
  const run=deps.run||execFileSync;
  const environment={...(deps.env||process.env),EV_IMAGE_TAG:tag};
  run('docker',['compose','--project-name',PROJECT,'-f',deps.composeFile||composePath,
    '--env-file',deps.envFile||envPath,'up','-d','--no-deps','--no-build','--wait',...ROLES],{
      env:environment,encoding:'utf8',timeout:TIMEOUT,maxBuffer:1024*1024,
    });
}

function probePostDeploy(plan,deps={}) {
  // A running container is not proof that a browser can use the staged backend.
  // Probe only private loopback TLS with certificate verification enabled.
  if(typeof deps.checkHttp==='function') {
    if(deps.checkHttp(plan)!==true)throw Error('Private staging HTTP readiness failed');
    return true;
  }
  const {parseEnv}=require('./staging-preflight.cjs');
  const source=fs.readFileSync(deps.envFile||envPath,'utf8');
  const {values,errors}=parseEnv(source);
  if(errors.length || !values.STAGING_HOST)throw Error('Reviewed staging host unavailable');
  const validated=require('./staging-health.cjs').parseArgs(
    ['--url','https://'+values.STAGING_HOST+':8443/','--tls-loopback'],
    deps.env||process.env);
  if(!validated.tlsLoopback)throw Error('Private TLS loopback mode required');
  (deps.nodeRun||execFileSync)(process.execPath,[
    path.resolve(__dirname,'staging-health.cjs'),'--url',validated.url.toString(),'--tls-loopback'],
    {encoding:'utf8',timeout:65000,maxBuffer:65536,stdio:['ignore','pipe','pipe'],
      env:deps.env||process.env});
  return true;
}
function verifyFormerTag(plan,deps={}) {
  // Never roll back to an image just because its tag and Docker image ID match.
  // Require the original reviewed OCI source metadata at every safe point too.
  const old=inspectImage(plan.old_ref,deps.run||execFileSync);
  const labels=old.Config?.Labels||{};
  if(old.Id!==plan.old_id || !SHA.test(plan.old_source_sha||'') ||
     labels['org.opencontainers.image.revision']!==plan.old_source_sha ||
     labels['org.opencontainers.image.source']!==SOURCE ||
     labels['com.creabiz.ev.staging.review']!=='true') {
    throw Error('Previous staging image identity or reviewed source changed');
  }
  return true;
}
function verifyCandidateTag(plan,deps={}) {
  // OCI labels are self-declared but must remain identical to the reviewed
  // immutable candidate at the last safe moment before and after Compose up.
  const candidate=inspectImage(plan.candidate_ref,deps.run||execFileSync);
  const labels=candidate.Config?.Labels||{};
  if(candidate.Id!==plan.candidate_id ||
    labels['org.opencontainers.image.revision']!==plan.source_sha ||
    labels['org.opencontainers.image.source']!==SOURCE ||
    labels['com.creabiz.ev.staging.review']!=='true') {
    throw Error('Staging candidate tag was replaced since release plan');
  }
  return true;
}
function verifyProtectedServices(plan,deps={},options={}) {
  const run=deps.run||execFileSync;
  const rows=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
  if(!checkSnapshot(rows,options).ok)throw Error('Private staging health or gateway exposure changed');
  for(const name of ['database','gateway']){
    if(rows.find(row=>row.Service===name)?.ID!==plan.protected_services?.[name]) {
      throw Error('Protected staging database or gateway container was replaced');
    }
  }
  return true;
}
function verifyRunning(expectedRef,expectedId,deps={}) {
  const run=deps.run||execFileSync;
  const rows=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
  if(!checkSnapshot(rows).ok || ROLES.some(role=>rows.find(x=>x.Service===role)?.Image!==expectedRef)) {
    throw Error('Running service health/port/image tag failed after staging change');
  }
  const images=ROLES.map(role=>rows.find(x=>x.Service===role)?.ID);
  if(images.some(id=>!id || !/^[a-f0-9]{12,64}$/.test(id)) ||
     new Set(images).size!==ROLES.length) throw Error('Missing or duplicate staging container ID');
  if(deps.expectedRoleIds && ROLES.some((role,i)=>deps.expectedRoleIds[role]!==images[i])) {
    throw Error('Running staging service changed since initial release plan');
  }
  const inspected=JSON.parse(String(run('docker',['container','inspect',...images],{
    encoding:'utf8',timeout:10000,maxBuffer:1024*1024,
  })));
  if(!Array.isArray(inspected) || inspected.length!==ROLES.length ||
     inspected.some((ctr,i)=>{
       const id=images[i];
       return !ctr || typeof ctr.Id!=='string' ||
         !/^[a-f0-9]{64}$/.test(ctr.Id) || !ctr.Id.startsWith(id) ||
         ctr.Image!==expectedId ||
         ctr.State?.Running!==true || ctr.State?.Status!=='running' ||
         ctr.Config?.Labels?.['com.docker.compose.project']!==PROJECT ||
         ctr.Config?.Labels?.['com.docker.compose.service']!==ROLES[i];
     })) {
    throw Error('Actual running container identity, role or image differs from reviewed release');
  }
  // The image/container inspect itself must not race with a concurrent stage
  // update; validate that Compose still sees the same three role IDs and tags.
  const after=parseSnapshot(localDockerSnapshot(deps.env||process.env,run));
  if(!checkSnapshot(after).ok || ROLES.some((role,i)=>{
    const row=after.find(x=>x.Service===role);
    return row?.ID!==images[i] || row?.Image!==expectedRef;
  })) throw Error('Staging app containers changed during immutable image review');
  return true;
}

function acquireLock(deps={}) {
  // A crash deliberately leaves a real owner-only lock for operator review.
  // Never assume that a lock at the same pathname is still the inode we own.
  const file=deps.lockPath || '/tmp/ev-staging-agent10-release.lock';
  const ancestors=ancestorSnapshot(file);
  const flags=fs.constants.O_WRONLY | fs.constants.O_CREAT | fs.constants.O_EXCL |
    (fs.constants.O_NOFOLLOW || 0);
  // O_EXCL refuses existing files and symlinks, including dangling symlinks.
  const fd=fs.openSync(file,flags,0o600);
  const original=fs.fstatSync(fd);
  const checkOwned=()=>{
    assertAncestorsUnchanged(ancestors);
    const current=fs.lstatSync(file);
    const opened=fs.fstatSync(fd);
    if(!current.isFile() || current.isSymbolicLink() ||
       current.dev!==original.dev || current.ino!==original.ino ||
       opened.dev!==original.dev || opened.ino!==original.ino ||
       current.nlink!==1 || opened.nlink!==1 ||
       (process.platform!=='win32' && ((current.mode & 0o077)!==0 ||
         (opened.mode & 0o077)!==0))) {
      throw Error('Staging release lock identity changed; operator reconciliation required');
    }
    return true;
  };
  try {
    if(!original.isFile() || original.nlink!==1 ||
       (process.platform!=='win32' && (original.mode & 0o077)!==0)) {
      throw Error('Staging release lock was not created privately');
    }
    fs.writeSync(fd,JSON.stringify({project:PROJECT,pid:process.pid,
      started:new Date().toISOString()})+'\n');
    fs.fsyncSync(fd);
    checkOwned();
  } catch(error) {
    // If creating the lock failed after O_EXCL, never unlink a pathname that
    // may now belong to a different process. Retain uncertain locks for review.
    fs.closeSync(fd);
    throw error;
  }
  let attempted=false;
  const unlock=()=>{
    if(attempted)throw Error('Staging release lock cleanup already attempted');
    attempted=true;
    try {
      checkOwned();
      fs.unlinkSync(file);
    } finally {
      fs.closeSync(fd);
    }
  };
  // Check during the operation, not only after a possible mutation.
  unlock.assertOwned=()=>{
    try {return checkOwned();} catch {throw new ReleaseLockIntegrityError();}
  };
  return unlock;
}
function apply(config,deps={}) {
  // Acquire a shared release lock before inspecting the local deployment.
  const unlock=acquireLock(deps);
  try {
    const target=outputJournal(config.journal);
    const envFile=deps.envFile||envPath;
    const baseline=privateEnv.capture(envFile);
    const reviewedCompose=deps.composeFile||composePath;
    const composeBaseline=composeIntegrity.capture(reviewedCompose);
    const plan=inspectPlan(config,{...deps,stagingEnvSnapshot:baseline,stagingComposeSnapshot:composeBaseline});
    const saved=createReviewedJournal(target,plan);
    // Even when the checked-out source was clean during plan review, a
    // concurrent checkout/commit change must stop before Compose mutation.
    // Retain the PREPARED-only private journal for operator reconciliation.
    privateEnv.assertUnchanged(envFile,baseline);
    composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
    verifyCheckoutSource(config,deps);
    // If a local tag was re-pointed after plan inspection, refuse before
    // touching application containers. Preserve PREPARED-only journal evidence.
    verifyFormerTag(plan,deps);
    verifyCandidateTag(plan,deps);
    // Any concurrent change since inspection invalidates the saved rollback
    // baseline. Fail before the first Compose mutation, keeping PREPARED only.
    verifyRunning(plan.old_ref,plan.old_id,{...deps,expectedRoleIds:plan.original_role_ids});
    verifyProtectedServices(plan,deps);
    verifyCheckoutSource(config,deps);
    privateEnv.assertUnchanged(envFile,baseline);
    composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
    // The protected-service snapshot and source checks above can take time.
    // Reconfirm the originally reviewed app containers before authorizing up.
    verifyRunning(plan.old_ref,plan.old_id,{...deps,expectedRoleIds:plan.original_role_ids});
    unlock.assertOwned();
    privateEnv.assertUnchanged(envFile,baseline);
    composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
    unlock.assertOwned();
    assertJournal(saved);
    appendReleaseJournal(saved,'RELEASE_STARTED');
    try {
      composeUp(config.tag,deps);
      unlock.assertOwned();
      verifyRunning(plan.candidate_ref,plan.candidate_id,deps);
      verifyProtectedServices(plan,deps);
      verifyFormerTag(plan,deps);
      verifyCandidateTag(plan,deps);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      probePostDeploy(plan,deps);
      // A slow HTTPS smoke is an independent race window. Recheck the
      // immutable app image and protected DB/gateway immediately before
      // recording release acceptance.
      verifyRunning(plan.candidate_ref,plan.candidate_id,deps);
      verifyProtectedServices(plan,deps);
      verifyFormerTag(plan,deps);
      verifyCandidateTag(plan,deps);
      privateEnv.assertUnchanged(envFile,baseline);
      composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
      unlock.assertOwned();
      appendReleaseJournal(saved,'RELEASE_VERIFIED',{service_count:3,private_http_routes_checked:true,production_accepted:false});
      return {ok:true,rollback_verified:false,plan};
    } catch(error) {
      // A lost lock means a competing operator may now own staging.
      // Do not initiate automatic recovery or publish terminal evidence.
      if(error instanceof ReleaseLockIntegrityError || error instanceof ReleaseJournalIntegrityError)throw error;
      unlock.assertOwned();
      appendReleaseJournal(saved,'RELEASE_UNCERTAIN_ROLLBACK_STARTED');
      // A changed .env can redirect a rollback to live integrations.
      // Preserve operator-reconciliation evidence instead of running Compose.
      try {
        privateEnv.assertUnchanged(envFile,baseline);
        composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
        // A replacement database or gateway invalidates the reviewed
        // recovery target before another application mutation is attempted.
        verifyProtectedServices(plan,deps,{allowUnreadyApplication:true});
        verifyFormerTag(plan,deps);
        privateEnv.assertUnchanged(envFile,baseline);
        composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
        unlock.assertOwned();
        assertJournal(saved);
        composeUp(plan.old_ref.split(':').slice(1).join(':'),deps);
        unlock.assertOwned();
        verifyRunning(plan.old_ref,plan.old_id,deps);
        verifyProtectedServices(plan,deps);
        probePostDeploy(plan,deps);
        verifyRunning(plan.old_ref,plan.old_id,deps);
        verifyProtectedServices(plan,deps);
        verifyFormerTag(plan,deps);
        privateEnv.assertUnchanged(envFile,baseline);
        composeIntegrity.assertUnchanged(reviewedCompose,composeBaseline);
        unlock.assertOwned();
        appendReleaseJournal(saved,'ROLLBACK_VERIFIED',{private_http_routes_checked:true,production_accepted:false});
        return {ok:false,rollback_verified:true,plan};
      } catch(error) {
        if(error instanceof ReleaseLockIntegrityError || error instanceof ReleaseJournalIntegrityError)throw error;
        unlock.assertOwned();
        appendReleaseJournal(saved,'OPERATOR_RECONCILIATION_REQUIRED',{production_accepted:false});
        return {ok:false,rollback_verified:false,plan};
      }
    }
  } finally {
    // A lock may be substituted after Compose has already changed containers.
    // This is never a mere preflight rejection; report uncertain state, and
    // retain any foreign lock and the original private release journal.
    try {unlock();} catch {throw new ReleaseLockIntegrityError();}
  }
}

function main(args=process.argv.slice(2),deps={}) {
  try {
    const config=parseArgs(args);
    // No actual deployments are performed in plan mode.
    if(config.mode==='plan') {
      const p=inspectPlan(config,deps);
      process.stdout.write(JSON.stringify({status:'READ_ONLY_STAGING_PLAN',...p},null,2)+'\n');
      return 0;
    }
    const outcome=apply(config,deps);
    process.stdout.write(outcome.ok?
      'PASS: staged app/worker/scheduler release verified; production acceptance NOT granted.\n' :
      outcome.rollback_verified?
        'FAIL: staging candidate did not pass; previous app image rollback verified. Inspect private journal.\n' :
        'FAIL: staging release uncertain; operator reconciliation required. Inspect private journal, do not touch database or issue real commands.\n');
    return outcome.ok?0:outcome.rollback_verified?1:3;
  }catch(error){
    if(error instanceof ReleaseJournalIntegrityError){
      process.stderr.write('FAIL: staging release journal identity uncertain; operator reconciliation required. Preserve the original journal before further action.\n');
      return 3;
    }
    if(error instanceof ReleaseLockIntegrityError){
      process.stderr.write('FAIL: staging release lock identity uncertain after possible container changes; operator reconciliation required. Inspect private journal before any further release or rollback.\n');
      return 3;
    }
    process.stderr.write('FAIL: staging-only release preflight, approval or journal invalid; release authorization not established.\n');
    return 2;
  }
}
if(require.main===module)process.exitCode=main();
module.exports={ReleaseLockIntegrityError,parseArgs,assertLocalSafety,verifyCheckoutSource,inspectImage,inspectPlan,outputJournal,createJournal,journal,acquireLock,reviewIsolatedConfig,reviewEffectiveCompose,composeUp,verifyRunning,verifyProtectedServices,verifyCandidateTag,verifyFormerTag,probePostDeploy,apply,main};
