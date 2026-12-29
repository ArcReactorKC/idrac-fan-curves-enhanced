<?php
require __DIR__.'/../src/usr/local/emhttp/plugins/idrac-fan-curves/include/cache.php';
function ok($x){if(!$x)throw new Exception('check failed at '.debug_backtrace()[0]['line']);}
$c=new IfcSample();
ok($c->status(0,60)==='waiting');
$c->update(1,['disk'=>22]);ok($c->status(2,60)==='ok');
$c->update(61,null,'timeout');ok($c->status(63,60)==='degraded' && $c->values['disk']===22);
ok($c->status(123,60)==='stale');
$c->update(124,['disk'=>23]);ok($c->status(125,60)==='recovering');
$c->update(180,['disk'=>24]);ok($c->status(181,60)==='ok');
$c->update(241,null,'timeout');$c->update(245,null,'timeout');ok($c->status(246,60)==='degraded');
$c->update(250,['disk'=>null]);ok($c->values['disk']===null);
ok($c->status(400,60)==='stale');
$c->update(401,['disk'=>22]);ok($c->status(402,60)==='recovering');
$c->update(420,null,'timeout');ok($c->status(421,60)==='recovering');
echo "cache checks passed\n";
