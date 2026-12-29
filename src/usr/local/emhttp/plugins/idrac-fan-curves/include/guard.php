<?php
/** Hardware policy, independent of UI presets. Missing policy always means Dell auto. */
function ifc_heartbeat(array $state): array {
    $alarm=$state['error']??null;
    if (!$alarm && !empty($state['failsafe'])) $alarm='CPU failsafe active';
    return ['ts'=>(int)($state['ts']??0),'mode'=>$state['mode']??'unknown',
        'monitor'=>$state['monitor']??true,'command_pct'=>$state['applied_pct']??null,
        'temperatures'=>(object)($state['temps']??[]),'rpm'=>(object)($state['readings']['fans']??[]),
        'storage_health'=>$state['storage_health']??[], 'alarm'=>$alarm,'candidate_pct'=>$state['candidate_pct']??null];
}

final class IfcGuard {
    private ?int $pct = null;
    private float $since = 0;
    public array $temps = [];
    public ?float $candidate = null;
    public bool $monitor = true;
    private array $steps = [];
    public function command(?int $pct, float $now): void {
        if ($pct===null) $this->steps=[];
        elseif ($this->pct !== $pct) {
            if ($this->pct===null) $this->since=$now;
            $this->steps[]=[$now,$pct];
        }
        $this->pct = $pct;
    }
    private static function curve($points, float $value, bool $rpm=false): float {
        if (!is_array($points) || count($points)<2 || !array_is_list($points)) throw new RuntimeException('Invalid curve');
        $x = $y = -1;
        foreach ($points as $point) {
            if (!is_array($point) || !array_is_list($point) || count($point)!==2 || !is_int($point[0]) || !is_int($point[1]) ||
                $point[0]<=$x || $point[1]<$y || $point[1]<1 || $point[1]>($rpm?100000:100)) throw new RuntimeException('Invalid curve point');
            [$x,$y]=$point;
        }
        if ($rpm && ($points[0][0]>30 || $x!==100)) throw new RuntimeException('RPM curve must span 30-100%');
        return ifc_interpolate($points,$value);
    }
    public function evaluate(array $cfg,array $s,array $r,array $storage,float $now): float {
        $this->temps = $storage;
        foreach (IFC_SENSORS as $k) $this->temps[$k]=ifc_sensor($r,$k);
        $this->monitor=($cfg['armed']??false)!==true;
        $fans=$cfg['fans']??array_keys($r['fans']);
        if (!$fans || count(array_unique($fans))!==count($fans) || ($r['cpus']===[]) || count($r['cpus'])!==($cfg['cpu_count']??count($r['cpus']))) throw new RuntimeException('CPU/fan inventory mismatch');
        foreach ($r['cpus'] as $t) if (!is_numeric($t) || $t<=0 || $t>125) throw new RuntimeException('Invalid CPU');
        foreach ($s['curves'] as $c) if ($c['enabled'] && $this->temps[$c['sensor']]===null) throw new RuntimeException('Missing '.$c['sensor']);
        if (!$this->monitor && (!isset($cfg['cpu_count'],$cfg['fans'],$cfg['rpm_floor']) || !in_array('cpu',array_column(array_filter($s['curves'],fn($c)=>$c['enabled']),'sensor'),true))) throw new RuntimeException('Commission CPU, fans and RPM floor first');
        while (count($this->steps)>1 && $this->steps[1][0]<=$now-25) array_shift($this->steps);
        $lowest=$this->steps ? min(array_column($this->steps,1)) : 30;
        $rpm=self::curve($cfg['rpm_floor']??[[30,1],[100,1]],$lowest,true);
        foreach ($fans as $name) {
            $v=$r['fans'][$name]??0;
            if ($v<=0 || ($this->pct!==null && $now-$this->since>=25 && $v<$rpm)) throw new RuntimeException("$name missing or below RPM floor");
        }
        $demand=30.0;
        $curves=$cfg['storage']??[];
        foreach (array_unique(array_merge(array_keys($curves),array_keys($storage))) as $id) {
            if (in_array($id,$cfg['exclude']??[],true)) continue;
            $v=$storage[$id]??null;
            if ($this->monitor && !isset($curves[$id])) continue;
            if (!is_numeric($v) || !is_finite((float)$v) || $v<=0 || $v>150) throw new RuntimeException("Invalid temperature: $id");
            if (!isset($curves[$id]) && $this->monitor) continue;
            if (!isset($curves[$id])) throw new RuntimeException("Uncommissioned: $id");
            $demand=max($demand,self::curve($curves[$id],$v));
        }
        return $demand;
    }
}