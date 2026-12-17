<?php
if (PHP_SAPI !== 'cli') { http_response_code(403); exit(1); }
require __DIR__.'/../app/core/Controller.php';
require __DIR__.'/../app/core/App.php';
require __DIR__.'/../app/core/Database.php';
require __DIR__.'/../app/core/DivisionalRequestGuard.php';
require __DIR__.'/../app/core/ClubAssetReceiptRules.php';
require __DIR__.'/../app/controllers/Manageassets.php';
require __DIR__.'/../app/controllers/Annualaudit.php';
require __DIR__.'/../app/controllers/Announcements.php';
require __DIR__.'/../app/controllers/Clubassetreceipt.php';
require __DIR__.'/../app/controllers/Clubfundcancel.php';
class Stage69TestController extends Controller {
    public function index(): void {}
    public function needs($id): void {}
    private function internal(): void {}
    protected function hidden(): void {}
    public static function staticHelper(): void {}
    public function __destruct() {}
}
class Stage69Statement extends PDOStatement {
    private array $params=[];
    public function execute(?array $params=null): bool { $this->params=$params??[]; return true; }
    public function fetchColumn(int $column=0): mixed { return $this->params===[7,3,'DivisionalTreasurer']?7:false; }
}
class Stage69PDO extends PDO {
    public int $queries=0;
    public function __construct() {}
    public function prepare(string $query,array $options=[]): PDOStatement|false {
        if (!str_contains($query,"status='Active'") || !str_contains($query,'division_id=?') || !str_contains($query,'role=?')) throw new LogicException('Unsafe query shape');
        $this->queries++; return new Stage69Statement;
    }
}
class Stage69ModeStatement extends PDOStatement {
    public function __construct(private mixed $value) {}
    public function fetchColumn(int $column=0): mixed { return $this->value; }
}
class Stage69ModePDO extends PDO {
    public int $sets=0;
    public function __construct(public mixed $mode,private bool $apply=true,private bool $fail=false) {}
    public function query(string $query,?int $fetchMode=null,mixed ...$fetchModeArgs): PDOStatement|false {
        if ($query!=='SELECT @@SESSION.sql_mode') throw new LogicException('Unexpected query');
        return new Stage69ModeStatement($this->mode);
    }
    public function exec(string $statement): int|false {
        if ($statement!=="SET SESSION sql_mode = CONCAT_WS(',', NULLIF(@@SESSION.sql_mode, ''), 'STRICT_TRANS_TABLES')") throw new LogicException('Unexpected SQL mode statement');
        $this->sets++;
        if ($this->fail) throw new PDOException('Injected session failure');
        if ($this->apply) $this->mode=($this->mode===''?'':$this->mode.',').'STRICT_TRANS_TABLES';
        return 0;
    }
}
$n=0; function check69(bool $ok,string $label): void { global $n; if(!$ok)throw new RuntimeException($label); $n++; echo "PASS $label\n"; }
try {
    foreach(['view','model','redirect','internal','hidden','staticHelper','__destruct','__construct','missing','../index'] as $method)check69(!App::routeAction(Stage69TestController::class,$method,2),'route rejects '.$method);
    check69(App::routeAction(Stage69TestController::class,'index',0),'index route retained');
    check69(!App::routeAction(Stage69TestController::class,'needs',0),'missing required route parameter');
    check69(App::routeAction(Stage69TestController::class,'needs',1),'required route parameter accepted');
    check69(App::routeAction(Manageassets::class,'index',0),'Manageassets alias retained');
    check69(App::routeAction(Annualaudit::class,'report',1),'Annualaudit alias retained');
    check69(App::routeAction(Announcements::class,'view',1),'announcement view override retained');
    check69(!App::routeAction(Announcements::class,'model',1),'announcement internal model helper blocked');
    check69(App::routeAction(Clubassetreceipt::class,'evidence',2),'asset evidence route retained');
    check69(App::routeAction(Clubfundcancel::class,'update',1),'fund cancellation action retained');
    check69(!App::routeAction(Clubfundcancel::class,'actor',0),'private officer helper blocked');
    check69(!App::routeAction(ClubAssetReceiptRules::class,'proof',1),'non-controller class blocked');
    foreach([[null,null],['',''],['a','b'],[[],[]],['Array',[]],[[], 'Array'],[1,'1']] as [$a,$b])check69(!DivisionalRequestGuard::validCsrf($a,$b),'invalid CSRF shape rejected');
    check69(DivisionalRequestGuard::validCsrf('token','token'),'matching scalar CSRF accepted');
    $pdo=new Stage69PDO;
    check69(DivisionalRequestGuard::active($pdo,7,3,'DivisionalTreasurer'),'active scoped assignment');
    check69(!DivisionalRequestGuard::active($pdo,7,4,'DivisionalTreasurer'),'changed division refused');
    check69(!DivisionalRequestGuard::active($pdo,7,3,'DivisionalCoordinator'),'changed role refused');
    check69(!DivisionalRequestGuard::active($pdo,8,3,'DivisionalTreasurer'),'inactive or unknown account refused');
    $before=$pdo->queries;
    check69(!DivisionalRequestGuard::active($pdo,7,3,'ClubTreasurer')&&$pdo->queries===$before,'unsupported role refused without query');
    $p=new Stage69ModePDO('NO_ENGINE_SUBSTITUTION'); Database::requireStrictSqlMode($p);
    check69($p->sets===1&&$p->mode==='NO_ENGINE_SUBSTITUTION,STRICT_TRANS_TABLES','strict mode added without removing existing modes');
    Database::requireStrictSqlMode($p); check69($p->sets===1,'strict mode setup is idempotent');
    $p=new Stage69ModePDO(''); Database::requireStrictSqlMode($p); check69($p->mode==='STRICT_TRANS_TABLES','empty SQL mode safely initialized');
    $p=new Stage69ModePDO('ANSI_QUOTES,STRICT_ALL_TABLES'); Database::requireStrictSqlMode($p); check69($p->sets===0,'existing STRICT_ALL_TABLES preserved');
    $p=new Stage69ModePDO('STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'); Database::requireStrictSqlMode($p); check69($p->sets===0,'existing STRICT_TRANS_TABLES preserved');
    $p=new Stage69ModePDO('',false); $blocked=false; try { Database::requireStrictSqlMode($p); } catch(RuntimeException $e) { $blocked=true; }
    check69($blocked,'fails closed when session remains non-strict');
    $p=new Stage69ModePDO('',true,true); $blocked=false; try { Database::requireStrictSqlMode($p); } catch(PDOException $e) { $blocked=true; }
    check69($blocked,'session SQL error prevents use of connection');
    $p=new Stage69ModePDO(false); $blocked=false; try { Database::requireStrictSqlMode($p); } catch(RuntimeException $e) { $blocked=true; }
    check69($blocked&&$p->sets===0,'unreadable SQL mode rejected');
    echo "$n Stage 6.9 security checks passed. No database or email accessed.\n";
} catch(Throwable $e){fwrite(STDERR,'FAIL '.$e->getMessage().PHP_EOL);exit(1);}
