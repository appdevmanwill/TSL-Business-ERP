<?php
namespace App\Http\Controllers;use App\Services\CompanyContext;use Illuminate\Http\Request;class CompanyController extends Controller{public function switch(Request$r,CompanyContext$ctx,int$company){$ctx->switch($r->user(),$company,$r);return redirect('/dashboard');}}
