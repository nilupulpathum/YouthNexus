<?php
require_once __DIR__.'/../core/ClubAssetReceiptRules.php';
class Clubassetreceipt extends Controller {
    private function actor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        $role=$_SESSION['user_role']??'';
        $scope=(int)($_SESSION[$role==='DivisionalTreasurer'?'division_id':'club_id']??0);
        if (!in_array($role,['DivisionalTreasurer','ClubTreasurer','ClubPresident','ClubSecretary'],true) || $scope<1) { http_response_code(403); exit('Access denied.'); }
        return [(int)$_SESSION['user_id'],$scope,$role];
    }
    private function id($value): int {
        $id=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) { http_response_code(404); exit('Delivery not found.'); }
        return $id;
    }
    private function receiptModel(): ClubAssetReceiptModel { return $this->model('ClubAssetReceiptModel'); }
    public function index($id=null): void {
        [$user,$scope,$role]=$this->actor();
        header('Cache-Control: private, no-store');
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));
        $m=$this->receiptModel();
        try {
            $data=$id===null?['deliveries'=>$m->listing($user,$scope,$role)]:$m->details($this->id($id),$user,$scope,$role);
        } catch (Throwable $e) { error_log('Club asset receipt view: '.$e->getMessage()); http_response_code(403); exit('Unable to load deliveries in your scope.'); }
        $flash=$_SESSION['club_asset_receipt_flash']??null; unset($_SESSION['club_asset_receipt_flash']);
        $this->view('clubassetreceipt/index',$data+compact('role','flash')+['csrfToken'=>$_SESSION['csrf_token']]);
    }
    public function update($id=null): void {
        [$user,$scope,$role]=$this->actor(); $id=$this->id($id);
        $token=$_POST['csrf_token']??null; $expected=$_SESSION['csrf_token']??null;
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !is_string($token) || $token==='' || !is_string($expected) || !hash_equals($expected,$token)) { http_response_code(403); exit('Invalid request. Refresh the form and check evidence size.'); }
        try {
            $in=static fn($key)=>ClubFundEvidence::input($_POST,$key);
            $type=$in('action');
            if (($role==='DivisionalTreasurer' && $type!=='Response') || ($role==='ClubTreasurer' && !in_array($type,['Observation','Reject','Accept','Receipt'],true)) || !in_array($role,['DivisionalTreasurer','ClubTreasurer'],true)) throw new RuntimeException('Action not allowed for your role.');
            $m=$this->receiptModel(); $data=$m->details($id,$user,$scope,$role);
            if (!$data['state'] || $data['transfer']->status!=='In-Transit') throw new RuntimeException('This delivery is not awaiting receipt.');
            $version=filter_var($in('version'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            if ($version===false) throw new InvalidArgumentException('Refresh this delivery.');
            if ($in('attested')!=='1') throw new InvalidArgumentException('Confirm that the evidence and physical verification are accurate.');
            $qty=$type==='Response'?null:ClubAssetReceiptRules::quantity($in('quantity'),in_array($type,['Observation','Reject'],true));
            $m->update($id,$user,$scope,$role,$version,$type,$qty,$in('reason'),$in('verified_date'),$in('notes'),ClubFundEvidence::upload($_FILES['evidence']??null));
            $_SESSION['club_asset_receipt_flash']=['type'=>'success','message'=>$type==='Receipt'?'Receipt confirmed. Only this verified batch was credited.':'Evidence and decision saved. No inventory credit was made.'];
        } catch (Throwable $e) {
            error_log('Club asset receipt update: '.$e->getMessage());
            $_SESSION['club_asset_receipt_flash']=['type'=>'error','message'=>$e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !($e instanceof PDOException))?$e->getMessage():'Unable to save delivery. No partial transaction was committed.'];
        }
        $this->redirect('clubassetreceipt/index/'.$id);
    }
    public function evidence($id=null,$event=null): void {
        [$user,$scope,$role]=$this->actor(); $id=$this->id($id); $event=$this->id($event);
        try { $row=$this->receiptModel()->evidence($id,$event,$user,$scope,$role); }
        catch (Throwable $e) { http_response_code(404); exit('Evidence not available.'); }
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$row->evidence_mime];
        header('Cache-Control: private, no-store, max-age=0'); header('X-Content-Type-Options: nosniff'); header('Content-Security-Policy: sandbox');
        header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="asset-evidence-'.$event.'.'.$ext.'"');
        header('Content-Length: '.(int)$row->evidence_size); echo $row->evidence_data; exit;
    }
}
