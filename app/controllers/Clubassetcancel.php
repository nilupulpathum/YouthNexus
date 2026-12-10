<?php
require_once __DIR__.'/../core/ClubAssetCancellationRules.php';
class Clubassetcancel extends Controller {
    private function actor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        $role=$_SESSION['user_role']??''; $division=(int)($_SESSION['division_id']??0);
        if (!in_array($role,['DivisionalTreasurer','DivisionalCoordinator'],true) || $division<1) { http_response_code(403); exit('Access denied.'); }
        return [(int)$_SESSION['user_id'],$division,$role];
    }
    private function number($value,int $min=1): int {
        $n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>$min]]);
        if ($n===false) throw new InvalidArgumentException('Invalid record or version. Refresh the page.'); return $n;
    }
    public function index($id=null): void {
        [$user,$division,$role]=$this->actor(); header('Cache-Control: private, no-store');
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));
        try { $m=$this->model('ClubAssetCancellationModel'); $data=$id===null?['requests'=>$m->listing($user,$division,$role)]:$m->details($this->number($id),$user,$division,$role); }
        catch(Throwable $e) { error_log('Asset cancellation view: '.$e->getMessage()); http_response_code(403); exit('Unable to load deletion requests in your division.'); }
        $flash=$_SESSION['asset_cancellation_flash']??null; unset($_SESSION['asset_cancellation_flash']);
        $this->view('clubassetcancel/index',$data+compact('role','flash','user')+['csrfToken'=>$_SESSION['csrf_token']]);
    }
    public function update($id=null): void {
        [$user,$division,$role]=$this->actor(); $token=$_POST['csrf_token']??null; $expected=$_SESSION['csrf_token']??null;
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !is_string($token) || $token==='' || !is_string($expected) || !hash_equals($expected,$token)) { http_response_code(403); exit('Invalid request.'); }
        try { $id=$this->number($id); } catch(Throwable $e) { http_response_code(404); exit('Transfer not found.'); }
        try {
            $in=static fn($k)=>ClubFundEvidence::input($_POST,$k); $action=$in('action');
            if (!in_array($action,$role==='DivisionalCoordinator'?['Approve','Reject']:['Request','Withdraw','Execute'],true)) throw new RuntimeException('Action not allowed for your role.');
            $proof=in_array($action,['Request','Execute'],true)?ClubFundEvidence::upload($_FILES['evidence']??null):null;
            $this->model('ClubAssetCancellationModel')->update($id,$user,$division,$role,$this->number($in('version'),0),$this->number($in('receipt_version')),$action,$in('notes'),$proof,$in('attested')==='1');
            $_SESSION['asset_cancellation_flash']=['type'=>'success','message'=>$action==='Execute'?'Transfer cancelled. Divisional stock restored once; original history retained.':ClubAssetCancellationRules::label($action).'. No stock changed.'];
        } catch(Throwable $e) { error_log('Asset cancellation update: '.$e->getMessage()); $_SESSION['asset_cancellation_flash']=['type'=>'error','message'=>$e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException))?$e->getMessage():'Unable to save deletion action. No partial transaction was committed.']; }
        $this->redirect('clubassetcancel/index/'.$id);
    }
    public function evidence($id=null,$event=null,$kind=null): void {
        [$user,$division,$role]=$this->actor();
        try { $id=$this->number($id); $event=$this->number($event); $row=$this->model('ClubAssetCancellationModel')->evidence($id,$event,$user,$division,$role,$kind==='dispatch'); }
        catch(Throwable $e) { http_response_code(404); exit('Evidence not available.'); }
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$row->evidence_mime];
        header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff'); header('Content-Security-Policy: sandbox'); header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="asset-cancellation-evidence-'.$event.'.'.$ext.'"'); header('Content-Length: '.(int)$row->evidence_size); echo $row->evidence_data; exit;
    }
}
