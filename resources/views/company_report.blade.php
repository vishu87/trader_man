<?php
$isTech = ($r->kind ?? '') === 'technical';
// the tiles show the company's CURRENT ratings (latest financial + latest technical); the report below is the one chosen
$fin  = $c->financial_rating;  $tech = $c->technical_rating;  $ov = $c->overall_rating;
$band = \App\Services\CompanyReviewer::band($ov !== null ? (float) $ov : null);
$own  = $isTech ? $r->technical_rating : $r->financial_rating;
$nm   = $c->name ?: $c->symbol;
$scoreRow = function ($rows, $defs) { $m = []; foreach ((array) $rows as $x) $m[$x['key'] ?? ''] = $x; return $m; };
$finScores  = $scoreRow($rep['financial_scores'] ?? [], $FIN);
$techScores = $scoreRow($rep['technical_scores'] ?? [], $TECH);
$sc = $rep['scorecard'] ?? [];
$chip = fn ($v) => $v === null ? 'n/a' : number_format((float) $v, 1);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>{{ $nm }} — AI {{ $isTech ? 'technical' : 'financial' }} review</title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
  :root { --navy:#14284B; --teal:#0E7C7B; --line:#D5DCE6; --soft:#F3F6FA; --ink:#1B2433; }
  * { box-sizing: border-box; }
  body { font: 14px/1.55 'IBM Plex Sans', -apple-system, 'Segoe UI', Arial, sans-serif; color: var(--ink); margin: 0; background: #E9EDF3; }
  .page { max-width: 920px; margin: 24px auto; background: #fff; padding: 40px 48px; box-shadow: 0 2px 14px rgba(20,40,75,.12); }
  h1 { color: var(--navy); font-size: 26px; margin: 0 0 2px; }
  h2 { color: var(--teal); font-size: 17px; margin: 28px 0 8px; padding-bottom: 4px; border-bottom: 2px solid var(--teal); }
  h3 { color: var(--navy); font-size: 14px; margin: 14px 0 6px; }
  .sub { color: #5B6678; margin-bottom: 14px; }
  table { border-collapse: collapse; width: 100%; margin: 6px 0 14px; font-size: 13px; }
  th { background: var(--navy); color: #fff; text-align: left; padding: 6px 9px; font-weight: 600; }
  td { padding: 6px 9px; border: 1px solid var(--line); vertical-align: top; }
  tbody tr:nth-child(even) td { background: var(--soft); }
  .cap { font-size: 12px; color: #5B6678; margin: 8px 0 2px; font-weight: 600; }
  .ratings { display: flex; gap: 12px; margin: 12px 0 6px; }
  .rating { flex: 1; border: 1px solid var(--line); border-top: 4px solid var(--teal); padding: 10px 14px; border-radius: 4px; }
  .rating.overall { border-top-color: var(--navy); background: var(--soft); }
  .rating .v { font-size: 30px; font-weight: 700; color: var(--navy); line-height: 1.1; }
  .rating .l { font-size: 11px; text-transform: uppercase; letter-spacing: .06em; color: #5B6678; }
  .tag { display: inline-block; padding: 2px 10px; border-radius: 12px; background: var(--navy); color: #fff; font-size: 12px; font-weight: 600; }
  .lvl-High { color: #B42318; font-weight: 600; } .lvl-Moderate { color: #B7791F; font-weight: 600; } .lvl-Low { color: #1A7F4B; font-weight: 600; }
  ul { margin: 4px 0 10px 18px; padding: 0; } li { margin: 2px 0; }
  .two { display: grid; grid-template-columns: 1fr 1fr; gap: 0 24px; }
  .src a { color: var(--teal); word-break: break-all; }
  .note { font-size: 12px; color: #5B6678; border-top: 1px solid var(--line); margin-top: 26px; padding-top: 10px; }
  .bar { display:flex; gap:8px; justify-content:flex-end; margin-bottom: 10px; }
  .bar button, .bar a { font: inherit; font-size: 13px; padding: 6px 14px; border: 1px solid var(--navy); background: #fff; color: var(--navy); border-radius: 4px; cursor: pointer; text-decoration: none; }
  @media print { body { background:#fff; } .page { box-shadow:none; margin:0; padding: 0; max-width:none; } .bar { display:none; } h2 { break-after: avoid; } table, .rating { break-inside: avoid; } }
</style>
</head>
<body>
<div class="page">
  <div class="bar"><button onclick="window.print()">Print / Save as PDF</button></div>

  <h1>{{ $nm }}</h1>
  <div class="sub">
    {{ $c->exchange }}:{{ $c->symbol }}@if($c->isin) · {{ $c->isin }}@endif
    @if($c->sector) · {{ $c->sector }}@endif @if($c->industry) / {{ $c->industry }}@endif
    <br>AI {{ $isTech ? 'technical' : 'financial' }} review · generated {{ substr((string) $r->created_at, 0, 16) }}@if($r->model) · {{ $r->model }}@endif @if($r->cost_usd !== null) · est. cost ${{ number_format((float) $r->cost_usd, 2) }}@endif @if(!$isTech) · data confidence: <b>{{ $r->data_confidence ?: 'n/a' }}</b>@endif
  </div>

  <div class="ratings">
    <div class="rating"><div class="l">Financial rating (latest)</div><div class="v">{{ $chip($fin) }}<span style="font-size:14px;color:#5B6678"> / 10</span></div></div>
    <div class="rating"><div class="l">Technical rating (latest)</div><div class="v">{{ $chip($tech) }}<span style="font-size:14px;color:#5B6678"> / 10</span></div></div>
    <div class="rating overall"><div class="l">Overall (70% financial + 30% technical)</div><div class="v">{{ $chip($ov) }}<span style="font-size:14px;color:#5B6678"> / 10</span></div><div>{{ $band }}</div></div>
  </div>
  <p>This report: <b>{{ $isTech ? 'technical' : 'financial' }} rating {{ $chip($own) }} / 10</b>@if($r->verdict && !$isTech) · final assessment: <span class="tag">{{ $r->verdict }}</span>@endif</p>

  @if(!empty($rep['company']['business_summary']))<p>{{ $rep['company']['business_summary'] }}</p>@endif

  @if($sc)
  <h2>Scorecard</h2>
  <table>
    <tbody>
      @foreach([['Business quality','business_quality'],['Financial risk','financial_risk'],['Valuation status','valuation_status'],['Fair value','fair_value'],['Horizon','horizon'],['Technical trend','technical_trend'],['Accumulation zone','accumulation_zone'],['Breakout entry','breakout_entry'],['Invalidation','invalidation']] as [$label, $k])
        @if(!empty($sc[$k]))<tr><td style="width:30%"><b>{{ $label }}</b></td><td>{{ $sc[$k] }}</td></tr>@endif
      @endforeach
    </tbody>
  </table>
  @if(!empty($rep['summary']))@foreach($rep['summary'] as $p)<p>{{ $p }}</p>@endforeach @endif
  @if(!empty($rep['bullets']))<ul>@foreach($rep['bullets'] as $b)<li>{{ $b }}</li>@endforeach</ul>@endif
  @if(!empty($sc['positives']) || !empty($sc['concerns']))
  <div class="two">
    <div><h3>Top positives</h3><ul>@foreach(($sc['positives'] ?? []) as $x)<li>{{ $x }}</li>@endforeach</ul></div>
    <div><h3>Main concerns</h3><ul>@foreach(($sc['concerns'] ?? []) as $x)<li>{{ $x }}</li>@endforeach</ul></div>
  </div>
  @endif
  @if(!empty($sc['monitor']))<h3>Things to monitor</h3><ul>@foreach($sc['monitor'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif
  @endif

  @foreach(($rep['sections'] ?? []) as $i => $sec)
    <h2>{{ $i + 1 }}. {{ $sec['title'] ?? '' }}</h2>
    @foreach(($sec['paragraphs'] ?? []) as $p)<p>{{ $p }}</p>@endforeach
    @if(!empty($sec['bullets']))<ul>@foreach($sec['bullets'] as $b)<li>{{ $b }}</li>@endforeach</ul>@endif
    @foreach(($sec['tables'] ?? []) as $t)
      @if(!empty($t['caption']))<div class="cap">{{ $t['caption'] }}</div>@endif
      <table>
        @if(!empty($t['headers']))<thead><tr>@foreach($t['headers'] as $h)<th>{{ $h }}</th>@endforeach</tr></thead>@endif
        <tbody>@foreach(($t['rows'] ?? []) as $row)<tr>@foreach($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>@endforeach</tbody>
      </table>
    @endforeach
  @endforeach

  @if(!$isTech && !empty($finScores))
  <h2>Financial rating — parameter scores</h2>
  <table>
    <thead><tr><th>Parameter</th><th>Weight</th><th>Score</th><th>Rationale</th></tr></thead>
    <tbody>
      @foreach($FIN as $k => [$label, $w])
        <tr><td>{{ $label }}</td><td>{{ $w }}%</td><td>{{ isset($finScores[$k]) ? $chip($finScores[$k]['score']) : 'n/a' }}</td><td>{{ $finScores[$k]['rationale'] ?? '' }}</td></tr>
      @endforeach
      <tr><td><b>Financial rating</b></td><td>100%</td><td><b>{{ $chip($r->financial_rating) }}</b></td><td></td></tr>
    </tbody>
  </table>
  @endif

  @if(!empty($techScores))
  <h2>Technical rating — parameter scores</h2>
  <table>
    <thead><tr><th>Parameter</th><th>Weight</th><th>Score</th><th>Rationale</th></tr></thead>
    <tbody>
      @foreach($TECH as $k => [$label, $w])
        <tr><td>{{ $label }}</td><td>{{ $w }}%</td><td>{{ isset($techScores[$k]) ? $chip($techScores[$k]['score']) : 'n/a' }}</td><td>{{ $techScores[$k]['rationale'] ?? '' }}</td></tr>
      @endforeach
      <tr><td><b>Technical rating</b></td><td>100%</td><td><b>{{ $chip($r->technical_rating) }}</b></td><td></td></tr>
    </tbody>
  </table>
  @endif

  @if(!empty($rep['risks']))
  <h2>Risks</h2>
  <table>
    <thead><tr><th>Area</th><th>Level</th><th>Note</th></tr></thead>
    <tbody>@foreach($rep['risks'] as $x)<tr><td>{{ $x['area'] }}</td><td class="lvl-{{ $x['level'] }}">{{ $x['level'] }}</td><td>{{ $x['note'] }}</td></tr>@endforeach</tbody>
  </table>
  @endif

  @if(!empty($rep['valuation']))
  <h2>Valuation</h2>
  <table>
    <thead><tr><th>Bear fair value</th><th>Base fair value</th><th>Bull fair value</th><th>Status</th></tr></thead>
    <tbody><tr>
      @foreach(['bear_fair_value','base_fair_value','bull_fair_value'] as $k)<td>{{ isset($rep['valuation'][$k]) ? '₹' . number_format((float) $rep['valuation'][$k], 0) : 'unverified' }}</td>@endforeach
      <td>{{ $rep['valuation']['status'] ?? '' }}</td>
    </tr></tbody>
  </table>
  <p>{{ $rep['valuation']['note'] ?? '' }}</p>
  @endif

  @if(!empty($rep['unverified']))<h2>Unverified data</h2><ul>@foreach($rep['unverified'] as $x)<li>{{ $x }}</li>@endforeach</ul>@endif

  @if(!empty($rep['sources']))
  <h2>Sources</h2>
  <ul class="src">@foreach($rep['sources'] as $s)<li>{{ $s['title'] }} — @if(preg_match('#^https?://#i', $s['url']))<a href="{{ $s['url'] }}" target="_blank" rel="noopener noreferrer">{{ $s['url'] }}</a>@else{{ $s['url'] }}@endif</li>@endforeach</ul>
  @endif

  <div class="note">AI-generated research for personal use, not investment advice. Fundamentals were gathered from the web by the model and may contain errors; items it could not verify are marked “unverified”. Technical reviews use this system's own stored candles, ChartInk signals and Fibonacci levels. Ratings are computed from the parameter scores using fixed weights.</div>
</div>
</body>
</html>
