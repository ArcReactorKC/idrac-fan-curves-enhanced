<?php
putenv("IFC_LOGFILE=/dev/null");
require __DIR__.'/../src/usr/local/emhttp/plugins/idrac-fan-curves/include/lib.php';
function demand($ok,$msg){ if (!$ok) {fwrite(STDERR,"FAIL: $msg\n");exit(1);} }
demand(class_exists('IfcGuard'), 'guard missing');
$cfg=['armed'=>true,'cpu_count'=>2,'fans'=>['Fan1','Fan2'],'rpm_floor'=>[[30,3000],[100,11000]],'storage'=>['bay1'=>[[20,30],[60,100]]],'exclude'=>['bay2']];
$r=ifc_readings([32,35],16,22,36,['Fan1'=>5000,'Fan2'=>5000]);
$s=ifc_defaults();$g=new IfcGuard();
function reject($fn,$reason){try{$fn();}catch(RuntimeException $e){demand(str_contains($e->getMessage(),$reason),$e->getMessage());return;}demand(false,$reason);}
$d=$g->evaluate($cfg,$s,$r,['bay1'=>40,'bay2'=>null],100);
demand($d===65.0,'storage interpolation');
reject(fn()=>$g->evaluate($cfg,$s,$r,['bay1'=>0],101),'bay1');
reject(fn()=>$g->evaluate($cfg,$s,array_replace($r,['cpus'=>[31]]),['bay1'=>30],102),'CPU');
reject(fn()=>$g->evaluate($cfg,$s,array_replace($r,['fans'=>['Fan1'=>5000]]),['bay1'=>30],103),'Fan2');
$g->command(80,104);$g->evaluate($cfg,$s,$r,['bay1'=>40],110);
reject(fn()=>$g->evaluate($cfg,$s,$r,['bay1'=>40],140),'RPM');
echo "guard tests passed\n";class GuardIO {
    public array $calls=[];
    public function read($gpu){global $r;return $r;}
    public function setAuto(){$this->calls[]='auto';}
    public function setManual(){$this->calls[]='manual';}
    public function setSpeed($n){$this->calls[]=$n;}
    public function setPcieCooling($x){$this->calls[]='pcie';}
}
$io=new GuardIO();$ctl=new IfcController($io,new IfcCalibration(null));
demand(method_exists($ctl,'supervise'),'supervisor missing');
$ctl->supervise($s,[],[]);
demand($io->calls===['auto'] && $ctl->state['candidate_pct']>=30,'monitor first');
$ctl->supervise($s,$cfg,['bay1'=>40]);demand(end($io->calls)===65,'storage override');
$ctl->supervise($s,$cfg,['bay1'=>20]);demand(end($io->calls)===65,'hold storage demand');
$g->command(85,141);
reject(fn()=>$g->evaluate($cfg,$s,$r,['bay1'=>40],143),'RPM');
$r['fans']['Fan1']=0;$ctl->supervise($s,$cfg,['bay1'=>40]);
demand(end($io->calls)==='auto' && $ctl->state['error'],'fan fault fallback');
$r['fans']['Fan1']=5000;$ctl->supervise($s,$cfg,['bay1'=>40]);
demand(end($io->calls)==='auto','fault must latch');
echo "supervision tests passed\n";
