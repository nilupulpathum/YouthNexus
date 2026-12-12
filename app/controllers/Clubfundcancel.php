<?php
require_once __DIR__.'/../core/ClubFundCancellationRules.php';
class Clubfundcancel extends Controller {
    private function actor(): array {
        if(empty($_SESSION['user_id']))$this->redirect('auth/signin');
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
        [$user,$scope,$role]=$this->actor();$token=$_POST['csrf_token']??null;$expected=$_SESSION['csrf_token']??null;
        if(($_SERVER['REQUEST_METHOD']??'')!=='POST'||!is_string($token)||!is_string($expected)||$expected===''||!hash_equals($expected,$token)){http_response_code(403);exit('Invalid request.');}
        try{$id=$this->number($id);}catch(Throwable $e){http_response_code(404);exit('Allocation not found.');}
        try{
            $in=static fn($k)=>ClubFundEvidence::input($_POST,$k);$action=$in('action');
            $proof=in_array($action,['Request','Confirm','Execute'],true)?ClubFundEvidence::upload($_FILES['evidence']??null):null;
            $this->model('ClubFundCancellationModel')->update($id,$user,$scope,$role,$this->number($in('version'),0),$this->number($in('reconciliation_version')),$action,$in('notes'),$proof,$in('attested')==='1',['mode'=>$in('settlement_mode'),'amount'=>$in('returned_amount'),'reference'=>$in('bank_reference'),'date'=>$in('bank_date')]);
            $_SESSION['fund_cancel_flash']=['type'=>'success','message'=>$action==='Execute'?'Cancellation executed. Original division commitment restored; no bank action or club credit.':ClubFundCancellationRules::label($action).'. No ledger change.'];
        }catch(Throwable $e){error_log('Fund cancellation update: '.$e->getMessage());$_SESSION['fund_cancel_flash']=['type'=>'error','message'=>$e instanceof InvalidArgumentException||($e instanceof RuntimeException&&!($e instanceof PDOException))?$e->getMessage():'Unable to save cancellation action. No partial transaction committed.'];}
        $this->redirect('clubfundcancel/index/'.$id);
    }
    public function evidence($id=null,$event=null,$kind=null): void {
        [$user,$scope,$role]=$this->actor();
        try{$id=$this->number($id);$event=$this->number($event);$e=$this->model('ClubFundCancellationModel')->evidence($id,$event,$user,$scope,$role,$kind==='original');}
        catch(Throwable $ex){http_response_code(404);exit('Evidence not available.');}
        $ext=['application/pdf'=>'pdf','image/png'=>'png','image/jpeg'=>'jpg'][$e->evidence_mime];header('Cache-Control: private, no-store');header('X-Content-Type-Options: nosniff');header('Content-Security-Policy: sandbox');header('Content-Type: application/octet-stream');header('Content-Disposition: attachment; filename="fund-cancellation-evidence-'.$event.'.'.$ext.'"');header('Content-Length: '.(int)$e->evidence_size);echo $e->evidence_data;exit;
    }
}
