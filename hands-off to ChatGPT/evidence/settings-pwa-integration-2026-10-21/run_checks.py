from pathlib import Path
import json,datetime,subprocess,os,hashlib,shutil
folder=Path(__file__).resolve().parent
root=folder.parents[2]
commands=[
 ('composer-validate',['composer.bat','validate','--strict']),
 ('composer-platform',['composer.bat','check-platform-reqs','--lock','--no-dev']),
 ('composer-audit',['composer.bat','audit','--format=json']),
 ('typecheck',['npm.cmd','run','typecheck']),
 ('build',['npm.cmd','run','build']),
 ('sqlite',['php','artisan','test','--compact']),
 ('mysql',['php','scripts/test_mysql.php']),
 ('pure-ledger',['php','scripts/pure_accounting_self_test.php']),
 ('worker-policy',['node','scripts/service_worker_test.mjs']),
 ('pwa-management',['node','scripts/pwa_management_test.mjs']),
 ('privacy-boundary',['node','scripts/privacy_boundary_test.mjs']),
 ('ui-contracts',['node','scripts/verify_ui_contracts.mjs']),
 ('settings-browser',['node','scripts/browser_settings_acceptance.mjs']),
 ('preview-browser',['node','scripts/browser_preview_acceptance.mjs']),
 ('financial-browser',['node','scripts/browser_financial_acceptance.mjs']),
 ('admin-browser',['node','scripts/browser_admin_acceptance.mjs']),
 ('privacy-browser',['node','scripts/pwa_privacy_acceptance.mjs']),
 ('concurrency',['php','scripts/concurrency_probe.php']),
 ('restore-drill',['php','scripts/local_restore_drill.php'])]
records=[]
env={**os.environ,'TSL_SETTINGS_ACCEPTANCE':'1','TSL_SETTINGS_ACCEPTANCE_READY':'1','TSL_PRIVACY_ACCEPTANCE_READY':'1','TSL_ADMIN_BROWSER_READY':'1'}
for name,command in commands:
 revision=subprocess.check_output(['git','rev-parse','HEAD'],cwd=root,text=True).strip()
 command[0]=shutil.which(command[0]) or command[0]
 start=datetime.datetime.now(datetime.timezone.utc).isoformat()
 result=subprocess.run(command,cwd=root,env=env,stdout=subprocess.PIPE,stderr=subprocess.STDOUT)
 log=folder/(name+'.log');log.write_bytes(result.stdout)
 records.append(dict(name=name,command=subprocess.list2cmdline(command),started_utc=start,finished_utc=datetime.datetime.now(datetime.timezone.utc).isoformat(),exit_code=result.returncode,log=log.name,log_sha256=hashlib.sha256(result.stdout).hexdigest(),source_revision=revision))
 (folder/'checks.json').write_text(json.dumps(records,indent=2),encoding='utf8')
 print(name+': exit '+str(result.returncode),flush=True)
 if result.returncode:
  print(result.stdout.decode('utf8',errors='replace')[-3500:],flush=True)
  raise SystemExit(result.returncode)
