<?php
// === ERROR DISPLAY ===
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);
header('Content-Type: text/html; charset=utf-8');


///////////////////////////////
// DB CONFIG
///////////////////////////////
$host = 'xxx';
$user = 'xxx';
$pass = 'xxx';
$db   = 'xxx';
$conn = new mysqli($host, $user, $pass, $db);
if ($conn->connect_error) { echo "[Unverified] DB connection failed."; exit; }

///////////////////////////////
// GET PARAMS
///////////////////////////////
$dxy_pow    = isset($_GET['dxy_pow']) ? floatval($_GET['dxy_pow']) : 2.0;
$cnlb_scale = isset($_GET['cnlb_scale']) ? strtolower($_GET['cnlb_scale']) : 'index'; // index|z|none
$roll_win   = isset($_GET['roll_win']) ? max(5, intval($_GET['roll_win'])) : 180;
$from       = isset($_GET['from']) ? $_GET['from'] : null;
$to         = isset($_GET['to'])   ? $_GET['to']   : date('Y-m-d');
$plot_from  = isset($_GET['plot_from']) ? $_GET['plot_from'] : '2014-10-01';
$btc_table  = isset($_GET['btc_table']) ? $_GET['btc_table'] : 'btc_usd_daily';

// Sub-panel indicator windows (now applied to the **selected asset**)
$mom_win    = isset($_GET['mom_win']) ? max(1, intval($_GET['mom_win'])) : 30;
$rsi_win    = isset($_GET['rsi_win']) ? max(2, intval($_GET['rsi_win'])) : 14;

// Yahoo symbol (server-side fetch)
$y_symbol   = isset($_GET['y_symbol']) ? trim($_GET['y_symbol']) : null; // e.g., ETH-USD or ^NDX
$y_interval = isset($_GET['y_interval']) ? trim($_GET['y_interval']) : '1wk';

// Backend config (not exposed)
$Y_HOST = 'yahoo-finance15.p.rapidapi.com';
$Y_KEY  = getenv('RAPIDAPI_KEY') ?: '';

///////////////////////////////
// PHP UTILS
///////////////////////////////
function fetch_series($conn, $table, $from=null, $to=null) {
    $where = [];
    if ($from) $where[] = "date >= '".$conn->real_escape_string($from)."'";
    if ($to)   $where[] = "date <= '".$conn->real_escape_string($to)."'";
    $sql = "SELECT date, value FROM `$table`";
    $sql .= $where ? " WHERE ".implode(" AND ", $where) : "";
    $sql .= ($where ? " AND " : " WHERE ") . " value IS NOT NULL";
    $sql .= " ORDER BY date ASC";
    $res = $conn->query($sql);
    if (!$res) return [[],[]];
    $dates=[]; $vals=[];
    while ($row = $res->fetch_assoc()) {
        $d = substr($row['date'],0,10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) continue;
        $v = floatval($row['value']); if(!is_finite($v)) continue;
        $dates[] = $d; $vals[] = $v;
    }
    return [$dates, $vals];
}
function date_range_daily($start, $end) {
    $out=[]; $t=strtotime($start); $E=strtotime($end);
    while ($t <= $E) { $out[] = date('Y-m-d',$t); $t=strtotime('+1 day',$t); }
    return $out;
}
function ffill_to_calendar($dates,$vals,$start,$end){
    if(empty($dates)) return [[],[]];
    $all = date_range_daily($start,$end);
    $map = array_combine($dates,$vals);
    $out=[]; $last=null;
    foreach($all as $d){ if(isset($map[$d])) $last=$map[$d]; $out[]=$last; }
    return [$all,$out];
}
function align_and_ffill($series, $start, $end) {
    $all = date_range_daily($start,$end);
    $out=[];
    foreach($series as $key=>$sv){
        $map = array_combine($sv['dates'],$sv['vals']);
        $v=[]; $last=null;
        foreach($all as $d){ if(isset($map[$d])) $last=$map[$d]; $v[]=$last; }
        $out[$key]=['dates'=>$all,'vals'=>$v];
    }
    return $out;
}
function index_100($arr){
    $base=null; foreach($arr as $v){ if($v!==null && is_finite($v)){ $base=$v; break; } }
    if($base===null || $base==0) return $arr;
    $o=[]; foreach($arr as $v){ $o[] = ($v===null?null:($v/$base)*100.0); } return $o;
}
function zscore_array($arr){
    $vals = array_values(array_filter($arr, fn($x)=>$x!==null && is_finite($x)));
    if(empty($vals)) return $arr;
    $mu = array_sum($vals)/count($vals);
    $sd = 0.0; foreach($vals as $v){ $sd += ($v-$mu)*($v-$mu); } $sd = sqrt($sd/count($vals));
    if($sd<=0) $sd=1.0;
    $o=[]; foreach($arr as $v){ $o[] = ($v===null?null:(($v-$mu)/$sd)); } return $o;
}
function safe_pow($x,$e){ if($x===null) return null; if($x<=0 && $e!=intval($e)) return null; return pow($x,$e); }
function log_series($arr){ $o=[]; foreach($arr as $v){ $o[] = ($v!==null && $v>0)?log($v):null; } return $o; }
function diff_series($arr){ $o=[]; $p=null; foreach($arr as $v){ if($p===null||$v===null){$o[]=null;} else {$o[]=$v-$p;} $p=$v; } return $o; }
function pct_change_window($arr,$win){
    $o=[]; for($i=0;$i<count($arr);$i++){
        if($arr[$i]===null || $i-$win<0 || $arr[$i-$win]===null || $arr[$i-$win]==0){ $o[]=null; }
        else { $o[] = ($arr[$i]/$arr[$i-$win]-1.0)*100.0; }
    } return $o;
}
function rsi_wilder($arr,$win){
    $o=array_fill(0,count($arr),null);
    if($win<2) return $o;
    $chg=[]; for($i=1;$i<count($arr);$i++){
        $a=$arr[$i]; $b=$arr[$i-1];
        $chg[$i] = ($a!==null && $b!==null) ? ($a-$b) : null;
    }
    $avg_gain=null; $avg_loss=null; $filled=false;
    for($i=1;$i<count($arr);$i++){
        if($chg[$i]===null){ $o[$i]=null; continue; }
        $gain = max(0.0,$chg[$i]); $loss = max(0.0,-$chg[$i]);
        if($i<$win){
            $avg_gain = ($avg_gain===null?0.0:$avg_gain) + $gain;
            $avg_loss = ($avg_loss===null?0.0:$avg_loss) + $loss;
            if($i==$win-1){ $avg_gain/=$win; $avg_loss/=$win; $filled=true; }
            $o[$i]=null; continue;
        }
        if($filled){
            $avg_gain = (($avg_gain*($win-1)) + $gain)/$win;
            $avg_loss = (($avg_loss*($win-1)) + $loss)/$win;
            $rs = ($avg_loss>0)? ($avg_gain/$avg_loss) : 999999;
            $o[$i] = 100.0 - (100.0/(1.0+$rs));
        } else { $o[$i]=null; }
    }
    return $o;
}
function rolling_corr(array $x, array $y, int $win): array {
    $n = min(count($x), count($y));
    $out = array_fill(0, $n, null);
    if ($win < 5 || $n === 0) return $out;
    for ($i = $win - 1; $i < $n; $i++) {
        $xs=[]; $ys=[];
        for ($j = $i - $win + 1; $j <= $i; $j++) {
            $xi = $x[$j] ?? null; $yi = $y[$j] ?? null;
            if ($xi !== null && is_finite($xi) && $yi !== null && is_finite($yi)) { $xs[]=$xi; $ys[]=$yi; }
        }
        $m = count($xs);
        if ($m < 5) { $out[$i]=null; continue; }
        $mx = array_sum($xs)/$m; $my = array_sum($ys)/$m;
        $num=0.0; $dx=0.0; $dy=0.0;
        for ($k=0;$k<$m;$k++){ $ax=$xs[$k]-$mx; $ay=$ys[$k]-$my; $num+=$ax*$ay; $dx+=$ax*$ax; $dy+=$ay*$ay; }
        $den = sqrt($dx*$dy);
        $out[$i] = ($den>0.0)? ($num/$den) : null;
    }
    return $out;
}

// Yahoo fetch (server-side, key from env), soft-fail only
function fetch_yahoo_symbol_series($symbol,$interval,$key,$host){
    if(!$symbol) return [[],[],'No symbol'];
    if(!$key)    return [[],[],'Yahoo key not configured'];
    $url = "https://".$host."/api/v1/markets/stock/history?symbol=".rawurlencode($symbol)."&interval=".rawurlencode($interval)."&diffandsplits=false";
    $ch = curl_init();
    curl_setopt_array($ch, [
        CURLOPT_URL => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_HTTPHEADER => [
            "x-rapidapi-host: ".$host,
            "x-rapidapi-key: ".$key
        ]
    ]);
    $resp = curl_exec($ch);
    $err  = curl_error($ch);
    curl_close($ch);
    if($err) return [[],[],"cURL Error: ".$err];
    $j = json_decode($resp,true);
    if(!$j || !isset($j['body']) || !is_array($j['body'])) return [[],[],"Unexpected JSON"];
    $dates=[]; $vals=[];
    foreach($j['body'] as $row){
        if(!isset($row['date']) || !isset($row['close'])) continue;
        $d = substr($row['date'],0,10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/',$d)) continue;
        $v = floatval($row['close']); if (!is_finite($v)) continue;
        $dates[]=$d; $vals[]=$v;
    }
    if(empty($dates)) return [[],[],"No data"];
    array_multisort($dates,SORT_ASC,$vals);
    return [$dates,$vals,null];
}

///////////////////////////////
// FETCH CORE SERIES
///////////////////////////////
list($cnlb_d,$cnlb_v) = fetch_series($conn,'ECONOMICS-CNLB',$from,$to);
list($cop_d,$cop_v)   = fetch_series($conn,'copper_usd',$from,$to);
list($gld_d,$gld_v)   = fetch_series($conn,'gold_usd',$from,$to);
list($dxy_d,$dxy_v)   = fetch_series($conn,'US-Dollar-Index',$from,$to);

// Optional DB overlays (we’ll still expose these in the selector)
$opt_tables = [
    'Gold'        => 'gold_usd',
    'Copper'      => 'copper_usd',
    'Nasdaq'      => 'nasdaq_usd',
    'Russell 2000'=> 'russell_2000_usd',
    'Silver'      => 'silver_usd',
    'SP500'       => 'SP500_usd',
    'Total3'      => 'TOTAL3',
];
$opt_data = [];
foreach($opt_tables as $lbl=>$tbl){
    list($od,$ov) = fetch_series($conn,$tbl,$from,$to);
    $opt_data[$lbl] = ['d'=>$od,'v'=>$ov];
}

// BTC (kept available if chosen)
list($btc_d,$btc_v) = fetch_series($conn,$btc_table,$from,$to);
if (empty($btc_d)) list($btc_d,$btc_v) = fetch_series($conn,'Bitcoin-USD',$from,$to);

// Yahoo symbol (server-side) — soft handling
$yahoo_series = null; $yahoo_err = null;
if ($y_symbol) {
    if ($Y_KEY) {
        list($yd,$yv,$yerr) = fetch_yahoo_symbol_series($y_symbol,$y_interval,$Y_KEY,$Y_HOST);
        if(empty($yerr) && !empty($yd)) $yahoo_series = ['label'=>"Yahoo (".$y_symbol.")", 'd'=>$yd, 'v'=>$yv];
        else $yahoo_err = $yerr ?: 'No Yahoo data';
    } else {
        $yahoo_err = 'Yahoo key not configured';
    }
}

// Guards — soft
if (empty($cop_d) || empty($gld_d) || empty($dxy_d) || empty($cnlb_d)) {
    echo "[Unverified] Missing one or more required series (copper/gold/dxy/cnlb)."; exit;
}

///////////////////////////////
// ALIGNMENT & CORE CALCS
///////////////////////////////
$start = min($cop_d[0], $gld_d[0], $dxy_d[0], $cnlb_d[0]);
$end   = max(end($cop_d), end($gld_d), end($dxy_d), end($cnlb_d), (!empty($btc_d)?end($btc_d):$start));
foreach($opt_data as $lbl=>$arr){ if(!empty($arr['d'])) $end = max($end, end($arr['d'])); }
if($yahoo_series) $end = max($end, end($yahoo_series['d']));
if ($from) $start = max($start, $from);
if ($to)   $end   = min($end, $to);

list($cnlb_all_d, $cnlb_all_v) = ffill_to_calendar($cnlb_d, $cnlb_v, $start, $end);
$aligned = align_and_ffill([
    'copper'=>['dates'=>$cop_d,'vals'=>$cop_v],
    'gold'  =>['dates'=>$gld_d,'vals'=>$gld_v],
    'dxy'   =>['dates'=>$dxy_d,'vals'=>$dxy_v],
    'btc'   =>['dates'=>$btc_d,'vals'=>$btc_v],
], $start, $end);

$dates  = $cnlb_all_d;
$copper = $aligned['copper']['vals'];
$gold   = $aligned['gold']['vals'];
$dxy    = $aligned['dxy']['vals'];
$btc    = $aligned['btc']['vals'];

$cnlb = $cnlb_all_v;
if ($cnlb_scale === 'index')      $cnlb = index_100($cnlb);
elseif ($cnlb_scale === 'z')      $cnlb = zscore_array($cnlb);

// GRI and index=100
$gri = [];
for ($i=0;$i<count($dates);$i++){
    $co=$copper[$i]; $go=$gold[$i]; $dx=$dxy[$i]; $cl=$cnlb[$i];
    if ($co===null||$go===null||$dx===null||$cl===null||$go==0){ $gri[]=null; continue; }
    $dxp = safe_pow($dx,$dxy_pow); if($dxp===null||$dxp==0){ $gri[]=null; continue; }
    $gri[] = ($co/$go) * ($cl/$dxp);
}
$gri_idx = index_100($gri);

// Precompute for initial corr vs BTC (page load)
$log_gri = log_series($gri_idx);
$log_btc = log_series($btc);
$dlog_gri= diff_series($log_gri);
$dlog_btc= diff_series($log_btc);
$corr    = rolling_corr($dlog_gri,$dlog_btc,$roll_win);

// Align optional overlays (for selector values)
$opt_aligned = [];
foreach($opt_data as $lbl=>$arr){
    $al = align_and_ffill([$lbl=>['dates'=>$arr['d'],'vals'=>$arr['v']]], $start,$end);
    $opt_aligned[$lbl] = $al[$lbl]['vals'];
}
if ($yahoo_series){
    $al = align_and_ffill(['yahoo'=>['dates'=>$yahoo_series['d'],'vals'=>$yahoo_series['v']]], $start,$end);
    $opt_aligned[$yahoo_series['label']] = $al['yahoo']['vals'];
}

// Plot mask (show from plot_from; calcs above used full history)
$mask=[]; for($i=0;$i<count($dates);$i++){ $mask[] = ($dates[$i] >= $plot_from); }
function apply_mask($arr,$mask){ $o=[]; for($i=0;$i<count($arr);$i++){ if($mask[$i]) $o[]=$arr[$i]; } return $o; }

$dates_p = apply_mask($dates,$mask);
$gri_p   = apply_mask($gri_idx,$mask);
$btc_p   = apply_mask($btc,$mask);
$corr_p  = apply_mask($corr,$mask);

// Prepare optional masked
$opt_p = [];
foreach($opt_aligned as $lbl=>$vals){ $opt_p[$lbl] = apply_mask($vals,$mask); }

// Choose default driver: Yahoo symbol if loaded, else BTC
$default_driver = ($yahoo_series ? $yahoo_series['label'] : 'BTC');

// Info tags
$info = [
  "GRI = (Copper/Gold) * CNLB / (DXY^$dxy_pow)",
  "CNLB scale: $cnlb_scale",
  "Roll window (days): $roll_win",
  "Momentum window (days): $mom_win",
  "RSI window: $rsi_win",
  "Plot from: $plot_from",
  "Calc range: $start → $end",
  "BTC table: $btc_table",
  ($yahoo_series ? "Yahoo loaded: ".$yahoo_series['label']." ($y_interval)" : ($y_symbol ? "Yahoo error: ".($yahoo_err??'unknown') : "Yahoo: none")),
];
?>
<!doctype html>
<html>
<head>
  <meta charset="utf-8" />
  <title>GRI — Dynamic Asset Driver</title>
  <script src="https://cdn.plot.ly/plotly-2.35.2.min.js"></script>
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <style>
    body { background:#0b0f14; color:#d7e1ea; font-family: system-ui, -apple-system, Segoe UI, Roboto, Ubuntu, "Helvetica Neue", Arial; margin:0; padding:16px;}
    .row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; margin-bottom:10px;}
    .grid { display:grid; grid-template-columns: 1fr 1fr; gap:18px; }
    @media(max-width:1100px){ .grid { grid-template-columns: 1fr; } }
    .card { background:#0f1520; border:1px solid #1b2533; border-radius:14px; padding:12px; box-shadow: 0 8px 24px rgba(0,0,0,0.35); }
    .pill { background:#122036; border:1px solid #21324a; color:#a9c1da; padding:4px 8px; border-radius:999px; font-size:12px; margin:0 6px 6px 0; display:inline-block;}
    .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, "Liberation Mono", monospace; }
    label { font-size:13px; color:#9fb0c3; }
    input, select, button { background:#122036; color:#d7e1ea; border:1px solid #21324a; border-radius:8px; padding:6px 8px; }
    button { cursor:pointer; }
    .chart { width:100%; height:560px; }
    .chart.tall { height:640px; }
    h2 span.assetname { color:#9fc2ff; }
  </style>
</head>
<body>

  <!-- Info tags -->
  <div class="row">
    <?php foreach ($info as $tag): ?>
      <span class="pill mono"><?php echo htmlspecialchars($tag); ?></span>
    <?php endforeach; ?>
  </div>

  <!-- Yahoo Symbol submission -->
  <form class="row" method="GET">
    <label>Yahoo Symbol
      <input type="text" name="y_symbol" placeholder="e.g. ETH-USD or ^NDX" value="<?php echo htmlspecialchars($y_symbol ?? ''); ?>">
    </label>
    <label>Interval
      <select name="y_interval">
        <?php foreach (['1d','1wk','1mo'] as $iv): ?>
          <option value="<?php echo $iv; ?>" <?php echo (($y_interval??'1wk')===$iv?'selected':''); ?>><?php echo $iv; ?></option>
        <?php endforeach; ?>
      </select>
    </label>
    <!-- preserve other params on submit -->
    <input type="hidden" name="plot_from" value="<?php echo htmlspecialchars($plot_from); ?>">
    <input type="hidden" name="dxy_pow" value="<?php echo htmlspecialchars($dxy_pow); ?>">
    <input type="hidden" name="cnlb_scale" value="<?php echo htmlspecialchars($cnlb_scale); ?>">
    <input type="hidden" name="roll_win" value="<?php echo htmlspecialchars($roll_win); ?>">
    <input type="hidden" name="mom_win" value="<?php echo htmlspecialchars($mom_win); ?>">
    <input type="hidden" name="rsi_win" value="<?php echo htmlspecialchars($rsi_win); ?>">
    <input type="hidden" name="btc_table" value="<?php echo htmlspecialchars($btc_table); ?>">
    <button type="submit">Load Yahoo Symbol</button>
    <?php if (!empty($yahoo_err)): ?>
      <span class="pill mono">Yahoo Error: <?php echo htmlspecialchars($yahoo_err); ?></span>
    <?php endif; ?>
  </form>

  <!-- Asset driver selector -->
  <div class="row">
    <label>Asset (Driver) — drives overlay, Momentum/RSI, Corr & Zones
      <select id="assetSelect">
        <option value="BTC">BTC</option>
        <?php foreach(array_keys($opt_p) as $lbl): ?>
          <option value="<?php echo htmlspecialchars($lbl); ?>"><?php echo htmlspecialchars($lbl); ?></option>
        <?php endforeach; ?>
        <?php if ($yahoo_series): ?>
          <option value="<?php echo htmlspecialchars($yahoo_series['label']); ?>"><?php echo htmlspecialchars($yahoo_series['label']); ?></option>
        <?php endif; ?>
      </select>
    </label>
  </div>

  <div class="grid">
    <div class="card">
      <h2>GRI (index=100) &amp; <span class="assetname">Asset</span> (log) + Momentum/RSI</h2>
      <div id="chart_main" class="chart tall"></div>
    </div>
    <div class="card">
      <h2>Rolling Corr(Δlog(GRI), Δlog(<span class="assetname">Asset</span>))</h2>
      <div id="chart_corr" class="chart"></div>
    </div>
  </div>

<script>
// ---------- DATA FROM PHP ----------
const dates = <?php echo json_encode($dates_p); ?>;
const gri   = <?php echo json_encode($gri_p, JSON_NUMERIC_CHECK); ?>;
const btc   = <?php echo json_encode($btc_p, JSON_NUMERIC_CHECK); ?>;
const rcorr_init = <?php echo json_encode($corr_p, JSON_NUMERIC_CHECK); ?>; // vs BTC initially
const rollWin = <?php echo (int)$roll_win; ?>;
const momWin  = <?php echo (int)$mom_win; ?>;
const rsiWin  = <?php echo (int)$rsi_win; ?>;
const defaultDriver = <?php echo json_encode($default_driver); ?>;

const optionalSeries = {
<?php
$first=true;
foreach($opt_p as $lbl=>$vals){
    if(!$first) echo ",\n";
    echo json_encode($lbl).": { x: ".json_encode($dates_p).", y: ".json_encode($vals, JSON_NUMERIC_CHECK)." }";
    $first=false;
}
if($yahoo_series){
    echo ",\n".json_encode($yahoo_series['label']).": { x: ".json_encode($dates_p).", y: ".json_encode($opt_p[$yahoo_series['label']], JSON_NUMERIC_CHECK)." }";
}
?>
};

// ---------- JS HELPERS ----------
function firstFinite(a){ for(let i=0;i<a.length;i++) if(a[i]!=null && isFinite(a[i])) return i; return -1; }
function index100(a){
  const i0 = firstFinite(a);
  if(i0<0 || !a[i0]) return a.slice();
  const base = a[i0];
  return a.map(v => (v==null? null : (v/base)*100.0));
}
function logSeries(a){ return a.map(v => (v!=null && v>0)? Math.log(v): null); }
function diffSeries(a){ const out=new Array(a.length).fill(null); for(let i=1;i<a.length;i++){ if(a[i]!=null && a[i-1]!=null) out[i]=a[i]-a[i-1]; } return out; }
function pctChangeWindow(a, win){
  const out = new Array(a.length).fill(null);
  for(let i=0;i<a.length;i++){
    if(a[i]==null || i-win<0 || a[i-win]==null || a[i-win]===0) continue;
    out[i] = (a[i]/a[i-win]-1)*100.0;
  }
  return out;
}
function rsiWilder(a, win){
  const out = new Array(a.length).fill(null);
  if(win<2) return out;
  let avgG=null, avgL=null, filled=false;
  for(let i=1;i<a.length;i++){
    const cur=a[i], prev=a[i-1];
    if(cur==null || prev==null){ out[i]=null; continue; }
    const ch = cur-prev;
    const g = Math.max(0, ch), l = Math.max(0, -ch);
    if(i<win){ avgG = (avgG??0)+g; avgL=(avgL??0)+l; if(i===win-1){ avgG/=win; avgL/=win; filled=true; } out[i]=null; continue; }
    if(filled){
      avgG = ((avgG*(win-1))+g)/win;
      avgL = ((avgL*(win-1))+l)/win;
      const rs = avgL>0 ? (avgG/avgL) : 999999;
      out[i] = 100 - 100/(1+rs);
    }
  }
  return out;
}
function rollingCorr(x,y,win){
  const n=Math.min(x.length,y.length), out=new Array(n).fill(null);
  if(win<5) return out;
  for(let i=win-1;i<n;i++){
    let xs=[], ys=[];
    for(let j=i-win+1;j<=i;j++){ const xi=x[j], yi=y[j]; if(xi!=null && isFinite(xi) && yi!=null && isFinite(yi)){ xs.push(xi); ys.push(yi); } }
    const m=xs.length; if(m<5){ out[i]=null; continue; }
    const mx=xs.reduce((s,v)=>s+v,0)/m, my=ys.reduce((s,v)=>s+v,0)/m;
    let num=0, dx=0, dy=0;
    for(let k=0;k<m;k++){ const ax=xs[k]-mx, ay=ys[k]-my; num+=ax*ay; dx+=ax*ax; dy+=ay*ay; }
    const den=Math.sqrt(dx*dy); out[i]=(den>0)? (num/den): null;
  }
  return out;
}
function rollingMax(a, L){
  const out=new Array(a.length).fill(null);
  for(let i=0;i<a.length;i++){
    let mx=null;
    for(let j=Math.max(0,i-L+1); j<=i; j++){ const v=a[j]; if(v!=null){ if(mx==null || v>mx) mx=v; } }
    out[i]=mx;
  }
  return out;
}
function slopeLogPerDay(a,L){
  const out=new Array(a.length).fill(null), lg=logSeries(a);
  for(let i=L;i<a.length;i++){ const A=lg[i], B=lg[i-L]; out[i]=(A!=null && B!=null)? (A-B)/L : null; }
  return out;
}
function buildZoneShapes(dates, gri, asset, paneTopLo=0.35, paneTopHi=1.0){
  const zoneWin = 30, zoneUp=0.0020, zoneDown=-0.0020, breakWin=60, breakEps=0.0;
  const gs = slopeLogPerDay(gri,   zoneWin);
  const as = slopeLogPerDay(asset, zoneWin);
  const gMax = rollingMax(gri, breakWin);
  const maskO=[], maskB=[], maskG=[];
  for(let i=0;i<dates.length;i++){
    const g=gs[i], a=as[i], gl=gri[i], mx=gMax[i];
    const upA=(a!=null && a>=zoneUp), dnA=(a!=null && a<=zoneDown);
    const upG=(g!=null && g>=zoneUp), dnG=(g!=null && g<=zoneDown), flatG=(g!=null && g<zoneUp);
    const breakout=(gl!=null && mx!=null && gl>=mx*(1+breakEps));
    maskO[i]=(dnA&&dnG); maskB[i]=(upA&&flatG); maskG[i]=(upA&&(upG||breakout));
  }
  for(let i=0;i<dates.length;i++){ if(maskG[i]){ maskB[i]=false; maskO[i]=false; } else if(maskB[i]){ maskO[i]=false; } }
  function toRanges(mask){ const out=[]; let s=null; for(let i=0;i<mask.length;i++){ if(mask[i]&&s===null) s=i; if((!mask[i]||i===mask.length-1)&&s!==null){ const e=mask[i]?i:i-1; if(e>=s) out.push([s,e]); s=null; } } return out; }
  const rO=toRanges(maskO), rB=toRanges(maskB), rG=toRanges(maskG);
  const colors={orange:'#f39c12', blue:'#2e86de', green:'#27ae60'};
  const shapes=[]; const band=(x0,x1,color)=>({type:'rect',xref:'x',yref:'paper',x0:x0,x1:x1,y0:paneTopLo,y1:paneTopHi,fillcolor:color,opacity:0.12,line:{width:0}});
  for(const [s,e] of rO) shapes.push(band(dates[s],dates[e],colors.orange));
  for(const [s,e] of rB) shapes.push(band(dates[s],dates[e],colors.blue));
  for(const [s,e] of rG) shapes.push(band(dates[s],dates[e],colors.green));
  return shapes;
}
// Clip series to range by nulling outside
function clipToRange(series, dates, x0, x1){
  if(!x0 || !x1) return series.slice();
  const t0=new Date(x0).getTime(), t1=new Date(x1).getTime();
  return series.map((v,i)=>{ const t=new Date(dates[i]).getTime(); return (t>=t0 && t<=t1)? v : null; });
}

const nameSpanEls = document.querySelectorAll('span.assetname');

// ---------- BUILD INITIAL PLOTS ----------
const traces = [];
// 0: GRI
traces.push({ x:dates, y:gri, name:'GRI (index=100)', type:'scatter', mode:'lines', line:{width:2}, xaxis:'x', yaxis:'y' });
// 1: Asset (will be replaced per selection; starts with BTC)
traces.push({ x:dates, y:btc, name:'BTC (log)', type:'scatter', mode:'lines', line:{width:2, dash:'dot'}, xaxis:'x', yaxis:'y2' });
// 2: Momentum (of selected asset)
traces.push({ x:dates, y:new Array(dates.length).fill(null), name:`Momentum (% over ${momWin}d)`, type:'scatter', mode:'lines', line:{width:2}, xaxis:'x2', yaxis:'y3' });
// 3: RSI (of selected asset)
traces.push({ x:dates, y:new Array(dates.length).fill(null), name:`RSI (${rsiWin})`, type:'scatter', mode:'lines', line:{width:2, dash:'dot'}, xaxis:'x2', yaxis:'y4' });

let layout = {
  paper_bgcolor:'#0f1520', plot_bgcolor:'#0f1520', font:{color:'#d7e1ea'}, legend:{orientation:'h', x:0, y:-0.12, font:{size:12}},
  margin:{l:60,r:60,t:30,b:50},
  grid:{rows:2, columns:1, pattern:'independent', roworder:'top to bottom'},
  xaxis:{ domain:[0,1], anchor:'y', showspikes:true, spikemode:'across', gridcolor:'#1b2533', zerolinecolor:'#1b2533' },
  yaxis:{ title:'GRI (index)', gridcolor:'#1b2533', zerolinecolor:'#1b2533', domain:[0.35,1] },
  yaxis2:{ title:'Asset (log)', type:'log', overlaying:'y', side:'right', gridcolor:'#1b2533', zerolinecolor:'#1b2533' },
  xaxis2:{ domain:[0,1], anchor:'y3', showspikes:true, spikemode:'across', gridcolor:'#1b2533', zerolinecolor:'#1b2533' },
  yaxis3:{ title:'Momentum (%)', domain:[0,0.28], anchor:'x2', gridcolor:'#1b2533', zerolinecolor:'#1b2533' },
  yaxis4:{ title:'RSI', overlaying:'y3', side:'right', range:[0,100], gridcolor:'#1b2533', zerolinecolor:'#1b2533' },
  shapes:[
    {type:'line', xref:'x2', yref:'y4', x0:dates[0], x1:dates[dates.length-1], y0:70, y1:70, line:{dash:'dot', width:1, color:'#999'}},
    {type:'line', xref:'x2', yref:'y4', x0:dates[0], x1:dates[dates.length-1], y0:30, y1:30, line:{dash:'dot', width:1, color:'#999'}}
  ]
};
const cfg = {responsive:true, displaylogo:false, modeBarButtonsToRemove:['lasso2d','select2d']};

Plotly.newPlot('chart_main', traces, layout, cfg);

// Corr panel
const tCorr = { x:dates, y:<?php echo json_encode($corr_p, JSON_NUMERIC_CHECK); ?>, name:'Rolling Corr', type:'scatter', mode:'lines', line:{width:2} };
let corrLayout = {
  paper_bgcolor:'#0f1520', plot_bgcolor:'#0f1520', font:{color:'#d7e1ea'}, legend:{orientation:'h', x:0, y:-0.12, font:{size:12}},
  margin:{l:60,r:60,t:30,b:50},
  xaxis:{ gridcolor:'#1b2533', zerolinecolor:'#1b2533', showspikes:true, spikemode:'across' },
  yaxis:{ title:'Corr', gridcolor:'#1b2533', zerolinecolor:'#1b2533' },
  shapes:[{type:'line', xref:'paper', x0:0, x1:1, y0:0, y1:0, line:{width:1, dash:'dot'}}]
};
Plotly.newPlot('chart_corr', [tCorr], corrLayout, cfg);

// ----- Driver selection, dynamic recompute (overlay, mom/RSI, corr, zones) -----
const assetSelect = document.getElementById('assetSelect');
let currentAsset = 'BTC';
let currentRange = null; // [x0,x1] or null

function getSeries(name){
  if(name==='BTC') return btc;
  if(optionalSeries[name]) return optionalSeries[name].y;
  return null;
}
function setAssetTitle(name){
  nameSpanEls.forEach(el => el.textContent = name);
  Plotly.relayout('chart_main', {'yaxis2.title': `${name} (log)`});
}
function recalcAndRender(name, x0=null, x1=null){
  const asset = getSeries(name) || btc;

  // Replace the overlay line (trace 1)
  Plotly.restyle('chart_main', {y:[asset], name:[`${name} (log)`]}, [1]);

  // Momentum/RSI of the **selected asset** (use index=100 normalization before RSI)
  const assetIdx = index100(asset);
  const assetClipped = clipToRange(assetIdx, dates, x0, x1);
  const momArr = pctChangeWindow(assetClipped, momWin);
  const rsiArr = rsiWilder(assetClipped, rsiWin);
  Plotly.restyle('chart_main', {y:[momArr], name:[`Momentum (% over ${momWin}d)`]}, [2]);
  Plotly.restyle('chart_main', {y:[rsiArr], name:[`RSI (${rsiWin})`]}, [3]);

  // Corr(Δlog(GRI), Δlog(asset)) for visible range only
  const griClipped = clipToRange(gri, dates, x0, x1);
  const rc = rollingCorr(diffSeries(logSeries(griClipped)), diffSeries(logSeries(assetClipped)), rollWin);
  Plotly.restyle('chart_corr', {y:[rc]});

  // Zones (top pane) based on selected asset
  const zoneShapes = buildZoneShapes(dates, gri, assetIdx, 0.35, 1.0);
  const baseShapes = [
    {type:'line', xref:'x2', yref:'y4', x0:dates[0], x1:dates[dates.length-1], y0:70, y1:70, line:{dash:'dot', width:1, color:'#999'}},
    {type:'line', xref:'x2', yref:'y4', x0:dates[0], x1:dates[dates.length-1], y0:30, y1:30, line:{dash:'dot', width:1, color:'#999'}}
  ];
  Plotly.relayout('chart_main', {
    shapes:[...baseShapes, ...zoneShapes],
    annotations:[{
      xref:'paper', yref:'paper', x:0.01, y:0.99, xanchor:'left', yanchor:'top',
      text:`Zones (asset: ${name}) — Orange=Both down · Blue=Asset up/GRI flat–down · Green=Both up or GRI breakout`,
      showarrow:false, font:{size:11, color:'#9fb0c3'}
    }]
  });

  // Toggle BTC visibility: only when BTC is the driver
  Plotly.restyle('chart_main', {visible:[true]}, [0]); // GRI always on
  Plotly.restyle('chart_main', {visible:[name==='BTC']}, [1]); // overlay line only shows if BTC?  We now *replace* trace 1 with asset always visible.
  // Actually show the selected asset always:
  Plotly.restyle('chart_main', {visible:[true]}, [1]);

  setAssetTitle(name);
}

assetSelect.value = defaultDriver;
currentAsset = defaultDriver;
recalcAndRender(currentAsset);
setAssetTitle(currentAsset);

// Change handler
assetSelect.addEventListener('change', () => {
  currentAsset = assetSelect.value;
  recalcAndRender(currentAsset, currentRange?.[0]||null, currentRange?.[1]||null);
});

// ----- Sync x-ranges + recompute for visible range -----
const mainDiv = document.getElementById('chart_main');
const corrDiv = document.getElementById('chart_corr');
let _syncLock = false;

function setRanges(x0, x1, source){
  if(_syncLock) return;
  _syncLock = true;
  currentRange = [x0,x1];
  if(source !== 'main'){
    Plotly.relayout('chart_main', {'xaxis.range':[x0,x1], 'xaxis2.range':[x0,x1]});
  } else {
    Plotly.relayout('chart_main', {'xaxis2.range':[x0,x1]});
  }
  if(source !== 'corr'){
    Plotly.relayout('chart_corr', {'xaxis.range':[x0,x1]});
  }
  _syncLock = false;

  // Recompute metrics for the *visible* range
  recalcAndRender(currentAsset, x0, x1);
}

mainDiv.on('plotly_relayout', (e) => {
  const x0 = e['xaxis.range[0]'] ?? e['xaxis2.range[0]'];
  const x1 = e['xaxis.range[1]'] ?? e['xaxis2.range[1]'];
  if(x0 && x1) setRanges(x0, x1, 'main');
});
corrDiv.on('plotly_relayout', (e) => {
  const x0 = e['xaxis.range[0]'], x1 = e['xaxis.range[1]'];
  if(x0 && x1) setRanges(x0, x1, 'corr');
});
</script>
</body>
</html>
