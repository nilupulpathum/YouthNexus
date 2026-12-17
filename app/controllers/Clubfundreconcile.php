<?php
require_once __DIR__ . '/../core/ClubFundEvidence.php';
class Clubfundreconcile extends Controller {
    private function actor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        $role=$_SESSION['user_role']??''; $sender=$role==='DivisionalTreasurer';
        $scope=(int)($_SESSION[$sender?'division_id':'club_id']??0);
        if (!in_array($role,['DivisionalTreasurer','ClubTreasurer'],true) || $scope<1) { http_response_code(403); exit('Access denied.'); }
        return [(int)$_SESSION['user_id'],$scope,$sender];
    }
    private function id($id): int {
        $v=filter_var($id,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($v===false) { http_response_code(404); exit('Record not found.'); }
        return $v;
    }
    private function model65(): ClubFundReconciliationModel { return $this->model('ClubFundReconciliationModel'); }
    public function index($id=null): void {
        [$user,$scope,$sender]=$this->actor(); $id=$this->id($id);
        header('Cache-Control: private, no-store');
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));
        try { $data=$this->model65()->details($id,$user,$scope,$sender); }
        catch (Throwable $e) { error_log('Club fund reconciliation view: '.$e->getMessage()); http_response_code(403); exit('Unable to load reconciliation in your scope. Check that Stage 6.5 is installed.'); }
        $flash=$_SESSION['club_reconcile_flash']??null; unset($_SESSION['club_reconcile_flash']);
        $this->view('clubfundreconcile/index',$data+compact('sender','flash')+['csrfToken'=>$_SESSION['csrf_token']]);
    }
    public function update($id=null): void {
        [$user,$scope,$sender]=$this->actor(); $id=$this->id($id);
        $token=$_POST['csrf_token']??null; $expected=$_SESSION['csrf_token']??null;
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !is_string($token) || $token==='' || !is_string($expected) || !hash_equals($expected,$token)) { http_response_code(403); exit('Invalid request. Check file size and refresh the form.'); }
        try {
            $m=$this->model65(); $in=static fn($key)=>ClubFundEvidence::input($_POST,$key);
            $version=filter_var($in('version'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
            if ($version===false) throw new InvalidArgumentException('Refresh this reconciliation.');
            $action=$in('action');
            // Reject unauthorized actions before accepting/reading evidence uploads.
            $m->details($id,$user,$scope,$sender);
            if ($sender && in_array($action,['payment','correction'],true)) {
                $correction=0;
                if ($action==='correction') { $correction=filter_var($in('correction_id'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]); if ($correction===false) throw new InvalidArgumentException('Choose a payment to correct.'); }
                $notes=ClubFundEvidence::text($in('notes'),500,$action!=='correction');
                $m->recordPayment($id,$user,$scope,$version,ClubFundEvidence::payment($_POST,$_FILES),$correction,$notes);
            } elseif ($sender && $action==='respond') {
                $m->respond($id,$user,$scope,$version,$in('reason'),$in('notes'));
            } elseif (!$sender && in_array($action,['report','reject','accept','receipt'],true)) {
                if ($in('receipt_attested')!=='1') throw new InvalidArgumentException('Confirm independent verification of the club bank records.');
                if ($action==='receipt') {
                    $accepted=filter_var($in('accepted_id')?:'0',FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
                    if ($accepted===false) throw new InvalidArgumentException('Invalid receipt selection.');
                    $proof=$accepted?null:ClubFundEvidence::upload($_FILES['receiving_evidence']??null);
                    $this->model('ClubFundAllocationModel')->receive($user,$scope,$id,$in('amount'),$in('reference'),$in('bank_date'),$proof,$version,$accepted);
                } else {
                    $m->report($id,$user,$scope,$version,$action,$in('amount'),$in('reference'),$in('bank_date'),$in('reason'),$in('notes'),ClubFundEvidence::upload($_FILES['receiving_evidence']??null));
                }
            } else throw new InvalidArgumentException('This action is not available to your role.');
            $_SESSION['club_reconcile_flash']=['type'=>'success','message'=>$action==='receipt'?'Receipt confirmed. Club ledger credited once.':'Reconciliation record saved. No additional ledger posting made.'];
        } catch (Throwable $e) {
            error_log('Club fund reconciliation update: '.$e->getMessage());
            $_SESSION['club_reconcile_flash']=['type'=>'error','message'=>$e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException))?$e->getMessage():'Unable to save reconciliation. No partial transaction was committed.'];
        }
        $this->redirect('clubfundreconcile/index/'.$id);
    }
    public function evidence($id=null,$event=null): void {
        [$user,$scope,$sender]=$this->actor(); $id=$this->id($id); $event=$this->id($event);
        try { $row=$this->model65()->evidence($id,$event,$user,$scope,$sender); }
        catch (Throwable $e) { http_response_code(404); exit('Evidence not available.'); }
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$row->evidence_mime];
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Content-Type-Options: nosniff'); header('Content-Security-Policy: sandbox');
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="fund-evidence-'.$event.'.'.$ext.'"');
        header('Content-Length: '.(int)$row->evidence_size);
        echo $row->evidence_data; exit;
    }
}
