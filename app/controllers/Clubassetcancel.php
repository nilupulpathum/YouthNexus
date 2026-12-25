<?php
require_once __DIR__.'/../core/ClubAssetCancellationRules.php';
class Clubassetcancel extends Controller {
    private function actor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        if (str_starts_with($_SESSION['user_role'] ?? '', 'Divisional')) { http_response_code(410); exit('Cancellation workflow retired.'); }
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
        $this->actor();
        http_response_code(410); exit('Cancellation workflow retired. Historical records are retained.');
    }
    public function evidence($id=null,$event=null,$kind=null): void {
        [$user,$division,$role]=$this->actor();
        try { $id=$this->number($id); $event=$this->number($event); $row=$this->model('ClubAssetCancellationModel')->evidence($id,$event,$user,$division,$role,$kind==='dispatch'); }
        catch(Throwable $e) { http_response_code(404); exit('Evidence not available.'); }
        $ext=['application/pdf'=>'pdf','image/jpeg'=>'jpg','image/png'=>'png'][$row->evidence_mime];
        header('Cache-Control: private, no-store'); header('X-Content-Type-Options: nosniff'); header('Content-Security-Policy: sandbox'); header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="asset-cancellation-evidence-'.$event.'.'.$ext.'"'); header('Content-Length: '.(int)$row->evidence_size); echo $row->evidence_data; exit;
    }
}
