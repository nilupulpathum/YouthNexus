<?php
class Clubfunds extends Controller {
    private function actor(): array {
        if (empty($_SESSION['user_id'])) $this->redirect('auth/signin');
        if (($_SESSION['user_role']??'')!=='ClubTreasurer' || (int)($_SESSION['club_id']??0)<1) { http_response_code(403); exit('Club Treasurer access required.'); }
        return [(int)$_SESSION['user_id'],(int)$_SESSION['club_id']];
    }
    public function index(): void {
        [$user,$club]=$this->actor();
        header('Cache-Control: private, no-store');
        if (empty($_SESSION['csrf_token'])) $_SESSION['csrf_token']=bin2hex(random_bytes(32));
        $model=$this->model('ClubFundAllocationModel');
        try { $records=$model->records($user,$club); $issues=$model->issues($club,false); }
        catch (Throwable $e) { http_response_code(403); exit('Unable to load club fund records.'); }
        $flash=$_SESSION['club_funds_flash']??null; unset($_SESSION['club_funds_flash']);
        $this->view('clubfunds/index',compact('records','issues','flash')+['csrfToken'=>$_SESSION['csrf_token'],'requestToken'=>($_SESSION['club_fund_request_token']=bin2hex(random_bytes(16)))]);
    }
    private function mutate(callable $action): void {
        [$user,$club]=$this->actor();
        $token=$_POST['csrf_token']??null; $expected=$_SESSION['csrf_token']??null;
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST' || !is_string($token) || !is_string($expected) || $token==='' || !hash_equals($expected,$token)) { http_response_code(403); exit('Invalid request.'); }
        try { $action($this->model('ClubFundAllocationModel'),$user,$club); $_SESSION['club_funds_flash']=['type'=>'success','message'=>'Fund record updated.']; }
        catch (Throwable $e) { $_SESSION['club_funds_flash']=['type'=>'error','message'=>($e instanceof InvalidArgumentException || ($e instanceof RuntimeException && !$e instanceof PDOException))?$e->getMessage():'Unable to update the fund record.']; }
        $this->redirect('clubfunds');
    }
    private function input(string $key): string {
        $v=$_POST[$key]??''; if (!is_string($v)) throw new InvalidArgumentException('Invalid input.'); return $v;
    }
    public function request(): void { $this->mutate(function($m,$u,$c) {
        $expected=$_SESSION['club_fund_request_token']??null;
        if (!is_string($expected) || !hash_equals($expected,$this->input('request_token'))) throw new InvalidArgumentException('This request form is stale. Refresh the page.');
        $m->request($u,$c,$this->input('amount'),$this->input('category'),$this->input('purpose'),$this->input('method'));
        unset($_SESSION['club_fund_request_token']);
    }); }
    // Stale Stage 6.4 links must not bypass the evidence workflow.
    public function receive($id=null): void { $this->actor(); $this->redirect('clubfundreconcile/index/'.(int)$id); }
    public function reportissue($id=null): void { $this->actor(); $this->redirect('clubfundreconcile/index/'.(int)$id); }
    public function resolveissue($id=null): void { $this->actor(); $this->redirect('clubfundreconcile/index/'.(int)$id); }
}
