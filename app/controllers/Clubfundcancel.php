<?php
require_once __DIR__.'/../core/ClubFundCancellationRules.php';
class Clubfundcancel extends Controller {
    private function actor(): array {
        if(empty($_SESSION['user_id']))$this->redirect('auth/signin');
        if (str_starts_with($_SESSION['user_role'] ?? '', 'Divisional')) { http_response_code(410); exit('Cancellation workflow retired.'); }
        $role=$_SESSION['user_role']??'';$scope=(int)($_SESSION[$role==='ClubTreasurer'?'club_id':'division_id']??0);
        if(!in_array($role,['ClubTreasurer','DivisionalTreasurer','DivisionalCoordinator'],true)||$scope<1){http_response_code(403);exit('Access denied.');}
        return [(int)$_SESSION['user_id'],$scope,$role];
    }
    private function number($v,int $min=1): int { $n=filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min]]);if($n===false)throw new InvalidArgumentException('Invalid record identifier.');return $n; }
    public function index($id=null): void {
        [$user,$scope,$role]=$this->actor();header('Cache-Control: private, no-store');
        if(empty($_SESSION['csrf_token']))$_SESSION['csrf_token']=bin2hex(random_bytes(32));
        try{$m=$this->model('ClubFundCancellationModel');$data=$id===null?['requests'=>$m->listing($user,$scope,$role)]:$m->details($this->number($id),$user,$scope,$role);}
        catch(Throwable $e){error_log('Fund cancellation view: '.$e->getMessage());http_response_code(403);exit('Unable to load cancellation in your scope.');}
        $flash=$_SESSION['fund_cancel_flash']??null;unset($_SESSION['fund_cancel_flash']);
        $this->view('clubfundcancel/index',$data+compact('role','flash')+['csrfToken'=>$_SESSION['csrf_token']]);
    }
    public function update($id=null): void {
        $this->actor();
        http_response_code(410); exit('Cancellation workflow retired. Historical records are retained.');
    }
    public function evidence($id=null,$event=null,$kind=null): void {
        [$user,$scope,$role]=$this->actor();
        try{$id=$this->number($id);$event=$this->number($event);$e=$this->model('ClubFundCancellationModel')->evidence($id,$event,$user,$scope,$role,$kind==='original');}
        catch(Throwable $ex){http_response_code(404);exit('Evidence not available.');}
        $ext=['application/pdf'=>'pdf','image/png'=>'png','image/jpeg'=>'jpg'][$e->evidence_mime];header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Content-Security-Policy: sandbox');header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="fund-cancellation-evidence-'.$event.'.'.$ext.'"');header('Content-Length: '.(int)$e->evidence_size);echo $e->evidence_data;exit;
    }
}
