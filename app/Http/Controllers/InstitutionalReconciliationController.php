<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Authorization\AuthCentralIdentityReview;
use Illuminate\Support\Str;
use App\Services\Authorization\InstitutionalReconciliation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class InstitutionalReconciliationController extends Controller
{
    public function index(Request $request, InstitutionalReconciliation $service, AuthCentralIdentityReview $review)
    {
        abort_unless($request->user()?->hasRole('System'),403);
        $filters = $request->validate(['scope'=>'nullable|in:all,roleless,unbound','account'=>'nullable|integer|min:1','provider'=>'nullable|boolean']);
        $query = $service->query();
        if (($filters['scope'] ?? null) === 'roleless') $query->whereDoesntHave('roles');
        if (($filters['scope'] ?? null) === 'unbound') $query->whereNull('authcentral_user_id');
        if (!empty($filters['account'])) $query->whereKey($filters['account']);
        $users = $query->orderBy('id')->paginate(25)->withQueryString();
        $rows = $service->rows($users->getCollection(),(bool)($filters['provider'] ?? false));
        $requests = DB::table('authcentral_identity_reviews as r')->leftJoin('users as u','u.id','=','r.user_id')
            ->orderByRaw("CASE WHEN r.status = 'pending' THEN 0 ELSE 1 END")->orderByDesc('r.id')
            ->select(['r.id','r.user_id','r.external_id','r.issuer','r.status','r.expires_at','r.reviewer_id','r.reason','r.created_at','u.name','u.email'])
            ->paginate(15,['*'],'review_page')->withQueryString();
        return response()->view('settings.institutional-reconciliation',[
            'users'=>$users,'rows'=>$rows,'requests'=>$requests,'filters'=>$filters,'reviewEnabled'=>$review->enabled(),
            'roleLabels'=>InstitutionalReconciliation::ROLE_LABELS,'identityLabels'=>InstitutionalReconciliation::IDENTITY_LABELS,
        ])->header('Cache-Control','private, no-store');
    }

    public function preview(Request $request, int $review, AuthCentralIdentityReview $service)
    {
        abort_unless($request->user()?->hasRole('System'),403);
        $record = DB::table('authcentral_identity_reviews')->where('id',$review)->first();
        abort_unless($record,404);
        abort_if((int)$record->user_id === $request->user()->id,403,'Independent reviewer required.');
        $target = User::find($record->user_id);
        $current = $target ? $service->fingerprint($target) : null;
        $matches = $target && $service->eligible($target) && $record->status === 'pending'
            && now()->lt(\Illuminate\Support\Carbon::parse($record->expires_at)) && hash_equals($record->access_fingerprint,$current);
        $token = Str::random(48);
        $request->session()->put('identity_review_preview', [
            'token'=>$token,'review'=>$review,'reviewer'=>$request->user()->id,
            'expires'=>now()->addMinutes(10)->timestamp,'matches'=>(bool)$matches,
        ]);
        return response()->view('settings.identity-review-preview',[
            'record'=>$record,'target'=>$target,'matches'=>$matches,'token'=>$token,'enabled'=>$service->enabled(),
        ])->header('Cache-Control','private, no-store');
    }

    public function decide(Request $request, int $review, AuthCentralIdentityReview $service)
    {
        abort_unless($request->user()?->hasRole('System'),403);
        abort_unless($service->enabled(),403,'Review decisions are disabled.');
        $reviewUser = DB::table('authcentral_identity_reviews')->where('id',$review)->value('user_id');
        abort_unless($reviewUser,404);
        abort_if((int)$reviewUser === $request->user()->id,403,'Independent reviewer required.');
        $data = $request->validate(['token'=>'required|string|max:100','decision'=>'required|in:approve,reject','confirm'=>'accepted',
            'reason'=>'required|string|min:10|max:1000','password'=>'required|string|max:4096']);
        $preview = $request->session()->get('identity_review_preview');
        abort_unless(is_array($preview) && $preview['review'] === $review && $preview['reviewer'] === $request->user()->id
            && $preview['expires'] >= now()->timestamp && hash_equals($preview['token'],$data['token']),409,'Review preview expired or invalid.');
        abort_if($data['decision'] === 'approve' && !$preview['matches'],409,'Proof is stale; request fresh verification.');
        $service->decide($review,$request->user()->id,$data['password'],$data['reason'],$data['decision'] === 'approve');
        $request->session()->forget('identity_review_preview');
        return redirect()->route('settings.institutional-reconciliation')->with('success','Identity review recorded. Roles and permissions were not changed.');
    }
}
