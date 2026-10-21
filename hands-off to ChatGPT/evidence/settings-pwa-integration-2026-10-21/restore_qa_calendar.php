<?php
require __DIR__.'/../../../vendor/autoload.php';
$app=require __DIR__.'/../../../bootstrap/app.php'; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if(!app()->environment('local') || config('database.connections.mysql.host')!=='127.0.0.1' || (int)config('database.connections.mysql.port')!==33316 || config('database.connections.mysql.database')!=='tsl_business_candidate' || config('services.ntk_ai.mode')!=='off') throw new RuntimeException('Local synthetic guard failed');
$f=json_decode(file_get_contents(storage_path('framework/testing/browser-fixture.json')),true,flags:JSON_THROW_ON_ERROR);
if(!str_starts_with($f['username'],'synthetic-qa-') || in_array((int)$f['company_id'],[66,67],true)) throw new RuntimeException('Fixture guard failed');
$c=App\Models\Company::findOrFail($f['company_id']); if($c->name!=='Synthetic Acceptance Business')throw new RuntimeException('Unexpected company');
$before=hash('sha256',json_encode(Illuminate\Support\Facades\DB::table('journal_entries')->where('company_id',$c->id)->orderBy('id')->get()));
$old=$c->timezone;
Illuminate\Support\Facades\DB::transaction(function()use($c){$c->update(['timezone'=>'Africa/Lagos']); app(App\Services\SettingService::class)->set($c->id,'localization','timezone','Africa/Lagos');});
$after=hash('sha256',json_encode(Illuminate\Support\Facades\DB::table('journal_entries')->where('company_id',$c->id)->orderBy('id')->get())); if($before!==$after)throw new RuntimeException('Unexpected journal change');
echo json_encode(['scope'=>'Synthetic QA fixture only; restore original calendar after failed harness cleanup','company_id'=>$c->id,'previous_timezone'=>$old,'restored_timezone'=>'Africa/Lagos','journal_entries_unchanged'=>true,'journal_entries_sha256'=>$after],JSON_PRETTY_PRINT);
