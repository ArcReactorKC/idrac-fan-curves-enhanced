<?php
// All ages use monotonic time. No stale samples survive a daemon restart.
final class IfcSample {
    public ?float $last=null;
    public array $values=[];
    public string $error='';
    private bool $blocked=false;
    private int $successes=0;
    public function update(float $ts,?array $values,string $error=''):void {
        $this->error=$error;
        if ($values===null) { $this->successes=0; return; }
        $this->last=$ts;
        $this->values=$values;
        if (++$this->successes>=2) $this->blocked=false;
    }
    public function status(float $now,int $period):string {
        if ($this->last===null) return 'waiting';
        $age=$now-$this->last;
        if ($age>=2*$period || $age<0) {
            $this->blocked=true;
            $this->successes=0;
            return 'stale';
        }
        if ($this->blocked) return 'recovering';
        return ($this->error!=='' || $age>$period+10)?'degraded':'ok';
    }
}

final class IfcCache {
    private array $samples=[], $due=[], $pending=[];
    public function tick(array $policy):array {
        $now=hrtime(true)/1e9;
        $values=$details=$issues=[];
        $block=$degraded=false;
        foreach (['nvme'=>15,'controller'=>30,'disks'=>60] as $key=>$period) {
            if (empty($policy[$key==='nvme'?'nvme':'perc'])) {
                unset($this->samples[$key]); continue;
            }
            $s=$this->samples[$key]??=new IfcSample();
            $s->status($now,$period); // Do not miss a stale transition between ticks.
            if (isset($this->pending[$key])) {
                [$proc,$file,$start]=$this->pending[$key];
                if (!proc_get_status($proc)['running']) {
                    proc_close($proc);
                    $result=json_decode((string)@file_get_contents($file),true);
                    @unlink($file);
                    unset($this->pending[$key]);
                    $s->update($start,$result['values']??null,$result['error']??(isset($result['values'])?'':'worker failed'));
                } elseif ($now-$start>($key==='disks'?48:12)) {
                    $s->update($start,null,'worker timeout');
                    proc_terminate($proc,9);
                }
            }
            if (!isset($this->pending[$key]) && $now>=($this->due[$key]??0)) {
                $file=IFC_RAM.'/sample-'.$key.'-'.getmypid();
                @unlink($file);
                $null=['file','/dev/null','w'];
                $p=proc_open([PHP_BINARY,__DIR__.'/sample.php',$key,$file], [['file','/dev/null','r'],$null,$null],$pipes,'/');
                if (is_resource($p)) $this->pending[$key]=[$p,$file,$now];
                else $s->update($now,null,'worker launch failed');
                $this->due[$key]=$now+$period;
            }
            $status=$s->status($now,$period);
            $details[$key]=['age_s'=>$s->last===null?null:round($now-$s->last),'state'=>$status,'error'=>$s->error];
            if ($status!=='ok') $issues[]="$key $status ".$s->error;
            if ($status==='degraded') $degraded=true;
            elseif ($status!=='ok') $block=true;
            $values+=$s->values;
        }
        return [$values,$details,$block,$degraded,implode('; ',$issues)];
    }
}
