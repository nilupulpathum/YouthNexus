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
        $this->actor();
        http_response_code(410); exit('Receipt workflow retired for divisional transfers. Historical evidence is retained.');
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
