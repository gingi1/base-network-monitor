<?php
/**
 * Plugin Name: GuenterWiestner Base Network Monitor
 * Description: Zeigt Base-Netzwerkdaten von growthepie mit dem Shortcode [guenterwiestner_base_monitor].
 * Version: 1.2.1
 * Requires at least: 6.2
 * Requires PHP: 7.4
 */

defined('ABSPATH') || exit;

const GW_BASE_CRON = 'gw_base_monitor_refresh';
const GW_BASE_DATA = 'gw_base_monitor_snapshot';
const GW_BASE_USDC_DATA = 'gw_base_monitor_usdc_snapshot';
const GW_BASE_USDC_ADDRESS = '0x833589fCD6eDb6E08f4c7C32D4f71b54bdA02913';

register_activation_hook(__FILE__, 'gw_base_monitor_activate');
register_deactivation_hook(__FILE__, 'gw_base_monitor_deactivate');
add_action(GW_BASE_CRON, 'gw_base_monitor_refresh');
add_action(GW_BASE_CRON, 'gw_base_monitor_refresh_usdc', 5);
add_action('init', static function () {
    if (!wp_next_scheduled(GW_BASE_CRON)) { wp_schedule_event(time() + 60, 'daily', GW_BASE_CRON); }
    add_shortcode('guenterwiestner_base_monitor', 'gw_base_monitor_render');
});

function gw_base_monitor_activate() {
    if (!wp_next_scheduled(GW_BASE_CRON)) {
        wp_schedule_event(time(), 'daily', GW_BASE_CRON);
    }
}

function gw_base_monitor_deactivate() {
    wp_clear_scheduled_hook(GW_BASE_CRON);
    wp_clear_scheduled_hook('gw_base_retry_usdc');
    wp_clear_scheduled_hook('gw_base_retry_network');
}

function gw_base_monitor_refresh_usdc() {
    $day = gmdate('Y-m-d');
    $samples = get_option(GW_BASE_USDC_DATA, []);
    if (isset($samples[$day])) {
        return;
    }

    $response = wp_safe_remote_post('https://mainnet.base.org', [
        'timeout' => 12,
        'redirection' => 0,
        'limit_response_size' => 8192,
        'headers' => ['Content-Type' => 'application/json'],
        'body' => wp_json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'eth_call',
            // ERC-20 totalSupply(), read at the finalized Base block.
            'params' => [['to' => GW_BASE_USDC_ADDRESS, 'data' => '0x18160ddd'], 'finalized'],
        ]),
    ]);
    if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
        gw_base_monitor_failure('usdc');
        return;
    }
    $payload = json_decode(wp_remote_retrieve_body($response), true);
    $result = $payload['result'] ?? null;
    if (!is_string($result) || !preg_match('/^0x[0-9a-f]{64}$/iD', $result)) {
        gw_base_monitor_failure('usdc');
        return;
    }

    delete_option('gw_base_error_usdc');
    $samples = get_option(GW_BASE_USDC_DATA, []);
    $samples[$day] = hexdec(substr($result, 2)) / 1e6;
    ksort($samples);
    update_option(GW_BASE_USDC_DATA, array_slice($samples, -180, null, true), false);
}

function gw_base_monitor_refresh() {
    $response = wp_safe_remote_get('https://api.growthepie.com/v1/fundamentals.json', [
        'timeout' => 20,
        'limit_response_size' => 16 * MB_IN_BYTES,
    ]);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        gw_base_monitor_failure('network');
        return;
    }

    $rows = json_decode(wp_remote_retrieve_body($response), true);
    if (!is_array($rows)) {
        gw_base_monitor_failure('network');
        return;
    }

    $today = new DateTimeImmutable('today', new DateTimeZone('UTC'));
    $oldest = $today->modify('-90 days')->format('Y-m-d');
    $today_key = $today->format('Y-m-d');
    $series = ['txcount' => [], 'daa' => [], 'txcosts_median_usd' => []];
    foreach ($rows as $row) {
        if (!is_array($row) || ($row['origin_key'] ?? '') !== 'base') {
            continue;
        }
        $metric = $row['metric_key'] ?? '';
        $day = $row['date'] ?? '';
        $value = $row['value'] ?? null;
        if (!is_string($metric) || !isset($series[$metric]) || !is_string($day)
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/D', $day)
            || $day < $oldest || $day >= $today_key
            || !is_numeric($value) || !is_finite((float) $value) || $value < 0) {
            continue;
        }
        $series[$metric][$day] = (float) $value;
    }

    $latest = get_option(GW_BASE_DATA, []);
    foreach ($series as $metric => $values) {
        if (!$values) {
            continue;
        }
        $merged = array_replace($latest[$metric] ?? [], $values);
        ksort($merged);
        $latest[$metric] = array_slice($merged, -90, null, true);
    }
    if (!array_filter($series)) { gw_base_monitor_failure('network'); return; }
    delete_option('gw_base_error_network');
    if ($latest) {
        update_option(GW_BASE_DATA, $latest, false);
    }
}

function gw_base_monitor_render($attributes = [], $content = null) {
    $intro = trim(wp_strip_all_tags((string) $content));
    $data = get_option(GW_BASE_DATA, []);
    $transactions = $data['txcount'] ?? [];
    if (!$transactions) {
        return '<section aria-label="Base Network Monitor"><h2>Base Network Monitor</h2>'
            . ($intro !== '' ? '<p>' . esc_html($intro) . '</p>' : '')
            . '<p>Die Base-Netzwerkdaten sind derzeit noch nicht verfügbar.</p></section>';
    }

    $utc = new DateTimeZone('UTC');
    $day = new DateTimeImmutable(array_key_last($transactions), $utc);
    $values = [];
    for ($offset = 29; $offset >= 0; --$offset) {
        $key = $day->modify("-{$offset} days")->format('Y-m-d');
        $values[$key] = $transactions[$key] ?? null;
    }
    $maximum = max(1, max($values));
    $recent = array_slice($values, -7);
    $previous = array_slice($values, -14, 7);
    $change = null;
    if (!in_array(null, $recent, true) && !in_array(null, $previous, true) && array_sum($previous) > 0) {
        $change = (array_sum($recent) / array_sum($previous) - 1) * 100;
    }
    $cards = [
        'txcount' => ['Transaktionen', 0, ''],
        'daa' => ['Aktive Absenderadressen', 0, ''],
        'txcosts_median_usd' => ['Mediane Transaktionsgebühr', 6, ' US-Dollar'],
    ];
    $day_key = $day->format('Y-m-d');
    $stale = $day < (new DateTimeImmutable('today', $utc))->modify('-3 days');
    ob_start();
    ?>
    <section aria-label="Base Network Monitor">
        <h2>Base Network Monitor</h2>
        <?php if ($intro !== '') : ?>
            <p><?php echo esc_html($intro); ?></p>
        <?php endif; ?>
        <p>Datenstand <?php echo esc_html($day->format('d.m.Y')); ?> (UTC)<?php echo $stale ? ' · letzter verfügbarer Stand' : ''; ?></p>
        <dl style="display:grid;grid-template-columns:repeat(auto-fit,minmax(12rem,1fr));gap:1rem">
            <?php foreach ($cards as $metric => [$label, $decimals, $unit]) : ?>
                <?php $value = $data[$metric][$day_key] ?? null; ?>
                <div style="border:1px solid #8794a8;border-radius:.75rem;padding:1rem">
                    <dt><?php echo esc_html($label); ?></dt>
                    <dd style="margin:0;font-size:1.35em;font-weight:700">
                        <?php echo esc_html($value === null ? 'Keine Tagesdaten' : number_format_i18n($value, $decimals) . $unit); ?>
                    </dd>
                </div>
            <?php endforeach; ?>
        </dl>
        <h3>Transaktionen pro Tag</h3>
        <?php if ($change !== null) : ?>
            <p style="color:<?php echo $change > 0 ? '#4ade80' : ($change < 0 ? '#fb7185' : 'inherit'); ?>"><?php echo esc_html(($change > 0 ? '+' : '') . number_format_i18n($change, 1)); ?> % in den letzten sieben Tagen des Diagramms gegenüber den sieben Tagen davor.</p>
        <?php endif; ?>
        <div aria-hidden="true" style="display:grid;grid-template-columns:repeat(30,minmax(0,1fr));align-items:end;gap:2px;height:9rem;border-bottom:1px solid #8794a8">
            <?php foreach ($values as $date => $value) : ?>
                <?php if ($value === null) : ?>
                    <div title="<?php echo esc_attr($date . ' · Keine Daten'); ?>" style="height:5px;border-bottom:2px dashed #8794a8"></div>
                <?php else : ?>
                    <div title="<?php echo esc_attr($date . ' · ' . number_format_i18n($value)); ?>" style="background:#2563eb;border-radius:3px 3px 0 0;min-height:1px;height:<?php echo esc_attr(number_format(100 * $value / $maximum, 3, '.', '')); ?>%"></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
        <p style="display:flex;justify-content:space-between"><span><?php echo esc_html($day->modify('-29 days')->format('d.m.Y')); ?></span><span><?php echo esc_html($day->format('d.m.Y')); ?></span></p>
        <details>
            <summary>Tageswerte als Tabelle ansehen</summary>
            <table>
                <thead><tr><th scope="col">Datum (UTC)</th><th scope="col">Transaktionen</th></tr></thead>
                <tbody>
                    <?php foreach (array_reverse($values, true) as $date => $value) : ?>
                        <tr><th scope="row"><?php echo esc_html($date); ?></th><td><?php echo esc_html($value === null ? 'Keine Daten' : number_format_i18n($value)); ?></td></tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </details>
        <p><small>Quelle <a href="https://www.growthepie.com/chains/base">growthepie</a> · <a href="https://creativecommons.org/licenses/by/4.0/">CC BY 4.0</a>. Auswahl und Wochenvergleich von GuenterWiestner.com.</small></p>
        <?php gw_base_monitor_render_usdc(); ?>
    </section>
    <?php
    return ob_get_clean();
}

function gw_base_monitor_render_usdc() {
    $samples = get_option(GW_BASE_USDC_DATA, []);
    ksort($samples);
    $uid = wp_unique_id('gw-usdc-');
    ?>
    <style>
    .gw-usdc{margin-top:2rem;padding:clamp(16px,4vw,32px);background:#101827;color:#e5edf8;border:1px solid #334155;border-radius:16px;min-width:0}.gw-usdc h3{color:#f1f5f9}.gw-usdc a{color:#93c5fd}.gw-usdc .gw-amount{font-size:clamp(24px,5vw,40px);font-weight:700;overflow-wrap:anywhere;margin:.5rem 0}.gw-usdc .gw-muted{color:#b4c1d4;font-size:.9rem}.gw-usdc .gw-comparisons{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:12px;margin:20px 0}.gw-usdc .gw-comparison{padding:14px;background:#172337;border-radius:10px;border:1px solid #334155}.gw-usdc .gw-comparison strong{display:block;font-size:1.2rem}.gw-usdc .gw-up{color:#4ade80}.gw-usdc .gw-down{color:#fb7185}.gw-usdc .gw-controls{display:flex;flex-wrap:wrap;gap:8px}.gw-usdc button{background:#1e293b;color:#e2e8f0;border:1px solid #64748b;border-radius:8px;padding:8px 14px;min-height:44px}.gw-usdc button[aria-pressed=true]{background:#2563eb;border-color:#60a5fa}.gw-usdc button:focus-visible,.gw-usdc input:focus-visible,.gw-usdc summary:focus-visible{outline:2px solid #93c5fd;outline-offset:3px}.gw-usdc svg{width:100%;height:auto;display:block;margin-top:16px}.gw-usdc input{width:100%;min-height:36px;accent-color:#60a5fa}.gw-usdc .gw-table{overflow-x:auto}.gw-usdc table{width:100%;color:#e2e8f0;margin-top:12px}.gw-usdc th,.gw-usdc td{padding:10px;border-color:#334155;text-align:left}.gw-usdc summary{cursor:pointer;padding:12px 0}.gw-usdc .gw-warning{padding:12px;border:1px solid #fbbf24;border-radius:8px;color:#fde68a}
    </style>
    <section class="gw-usdc" id="<?php echo esc_attr($uid); ?>" aria-label="USDC auf Base">
    <h3>USDC auf Base</h3>
    <?php if (!$samples) : ?>
    <p class="gw-warning">USDC-Daten sind aktuell nicht verfügbar. Der automatische Abruf wird erneut versucht.</p>
    <?php else :
    $date = new DateTimeImmutable(array_key_last($samples), new DateTimeZone('UTC'));
    $amount = end($samples);
    $stale = $date->format('Y-m-d') < gmdate('Y-m-d', time() - 2 * DAY_IN_SECONDS);
    ?>
    <p class="gw-muted">Ausgegebene native Tokenmenge</p>
    <p class="gw-amount"><?php echo esc_html(number_format_i18n($amount)); ?> <small>USDC</small></p>
    <p class="gw-muted">Messung vom <?php echo esc_html($date->format('d.m.Y')); ?> (UTC) · tägliche Aktualisierung</p>
    <?php if ($stale) : ?><p class="gw-warning" role="status">Der Datenabruf ist verzögert. Angezeigt wird der letzte erfolgreiche Messwert; fehlende Werte werden nicht geschätzt.</p><?php endif; ?>
    <div class="gw-comparisons">
    <?php foreach ([7,30,90] as $days) :
        $previous = $samples[$date->modify('-' . $days . ' days')->format('Y-m-d')] ?? null;
        $change = $previous !== null && $previous > 0 ? 100 * ($amount / $previous - 1) : null;
    ?>
    <div class="gw-comparison"><span><?php echo (int)$days; ?> Tage</span>
    <?php if ($change === null) : ?><strong>–</strong><small>Noch keine Vergleichsmessung</small>
    <?php else : ?><strong class="<?php echo $change > 0 ? 'gw-up' : ($change < 0 ? 'gw-down' : ''); ?>"><?php echo esc_html(($change > 0 ? '+' : '') . number_format_i18n($change,2)); ?> %</strong><small>gegenüber dem Tageswert</small><?php endif; ?>
    </div><?php endforeach; ?></div>
    <div class="gw-controls" aria-label="Zeitraum des USDC-Diagramms"><?php foreach ([7,30,90] as $days) : ?><button type="button" data-days="<?php echo (int)$days; ?>" aria-pressed="<?php echo $days === 30 ? 'true' : 'false'; ?>"><?php echo (int)$days; ?> Tage</button><?php endforeach; ?></div>
    <svg viewBox="0 0 720 260" role="img" aria-label="USDC-Bestand im Zeitverlauf"><text x="24" y="130" fill="#b4c1d4">Diagramm wird geladen. Alle Messwerte stehen in der Tabelle.</text></svg>
    <label class="gw-muted">Messwert auswählen<input type="range" min="0" max="0" value="0" aria-label="USDC-Tagesmessung auswählen"></label>
    <p class="gw-readout" aria-live="polite"></p>
    <p class="gw-muted gw-period"></p>
    <details><summary>Tagesmessungen zum USDC-Bestand</summary><div class="gw-table"><table><thead><tr><th scope="col">Datum (UTC)</th><th scope="col">Bestand (USDC)</th></tr></thead><tbody>
    <?php foreach (array_reverse($samples,true) as $day=>$value) : ?><tr><th scope="row"><?php echo esc_html($day); ?></th><td><?php echo esc_html(number_format_i18n($value)); ?></td></tr><?php endforeach; ?>
    </tbody></table></div></details>
    <script>
    (function(){
      const root=document.getElementById(<?php echo wp_json_encode($uid); ?>); if(!root)return;
      const all=Object.entries(<?php echo wp_json_encode($samples, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT); ?>), svg=root.querySelector('svg'), range=root.querySelector('input'), readout=root.querySelector('.gw-readout');
      const fmt=new Intl.NumberFormat('de-DE',{maximumFractionDigits:0});let points=[];
      function select(i){i=Math.max(0,Math.min(points.length-1,i));range.value=i;readout.textContent=points[i][0]+' (UTC) · '+fmt.format(points[i][1])+' USDC';const dot=svg.querySelector('.gw-dot');if(dot){dot.setAttribute('cx',points[i][2]);dot.setAttribute('cy',points[i][3]);}}
      function draw(days){const last=Date.parse(all[all.length-1][0]+'T00:00:00Z'),start=last-(days-1)*86400000;points=all.filter(p=>Date.parse(p[0]+'T00:00:00Z')>=start);const vals=points.map(p=>Number(p[1])),lo=Math.min(...vals),hi=Math.max(...vals),pad=Math.max((hi-lo)*.15,hi*.001),min=lo-pad,max=hi+pad;points=points.map(p=>[p[0],p[1],70+(Date.parse(p[0]+'T00:00:00Z')-start)/(Math.max(1,days-1)*86400000)*630,220-(p[1]-min)/(max-min)*190]);
      const ticks=[min,(min+max)/2,max].map(v=>{const y=220-(v-min)/(max-min)*190;return '<line x1="70" x2="700" y1="'+y+'" y2="'+y+'" stroke="#334155"/><text x="4" y="'+(y+4)+'" fill="#b4c1d4" font-size="12">'+(v/1e9).toFixed(2)+' Mrd.</text>';}).join('');
      let path='';points.forEach((p,i)=>{const gap=i&&Date.parse(p[0])-Date.parse(points[i-1][0])>86400000;path+=(i&&!gap?' L':' M')+p[2]+','+p[3];});svg.innerHTML=ticks+'<path d="'+path+'" fill="none" stroke="#60a5fa" stroke-width="3"/><circle class="gw-dot" r="5" fill="#bfdbfe"/><text x="70" y="250" fill="#b4c1d4" font-size="12">'+points[0][0]+'</text><text x="700" y="250" text-anchor="end" fill="#b4c1d4" font-size="12">'+points[points.length-1][0]+'</text>';range.max=points.length-1;select(points.length-1);root.querySelector('.gw-period').textContent=points.length+' vorhandene Tagesmessungen im gewählten Zeitraum · Datenlücken werden nicht verbunden.';root.querySelectorAll('button[data-days]').forEach(b=>b.setAttribute('aria-pressed',String(Number(b.dataset.days)===days)));}
      root.querySelectorAll('button[data-days]').forEach(b=>b.addEventListener('click',()=>draw(Number(b.dataset.days))));range.addEventListener('input',()=>select(Number(range.value)));svg.addEventListener('pointermove',e=>{const box=svg.getBoundingClientRect(),x=(e.clientX-box.left)/box.width*720;let i=0;points.forEach((p,j)=>{if(Math.abs(p[2]-x)<Math.abs(points[i][2]-x))i=j;});select(i);});draw(30);
    })();
    </script>
    <?php endif; ?>
    <p class="gw-muted">Quelle: <a href="https://basescan.org/token/<?php echo esc_attr(GW_BASE_USDC_ADDRESS); ?>" target="_blank" rel="noopener noreferrer nofollow">Circles nativer USDC-Vertrag auf Base</a>. Angezeigt wird die ausgegebene Tokenmenge. Die Messreihe beginnt mit dem ersten erfolgreichen Abruf. Vergleiche beziehen sich auf den letzten Messwert und den exakten Tageswert 7, 30 oder 90 Tage davor.</p>
    </section>
    <?php
}

/* Backup v1.1.0, 2026-12-14, UTF-8 Base64 (decode to restore original file):
PD9waHAKLyoqCiAqIFBsdWdpbiBOYW1lOiBHdWVudGVyV2llc3RuZXIgQmFzZSBOZXR3b3JrIE1vbml0b3IKICogRGVzY3JpcHRpb246IFplaWd0IEJhc2UtTmV0endlcmtkYXRlbiB2b24gZ3Jvd3RoZXBpZSBtaXQgZGVtIFNob3J0Y29kZSBbZ3VlbnRlcndpZXN0bmVyX2Jhc2VfbW9uaXRvcl0uCiAqIFZlcnNpb246IDEuMS4wCiAqIFJlcXVpcmVzIGF0IGxlYXN0OiA2LjIKICogUmVxdWlyZXMgUEhQOiA3LjQKICovCgpkZWZpbmVkKCdBQlNQQVRIJykgfHwgZXhpdDsKCmNvbnN0IEdXX0JBU0VfQ1JPTiA9ICdnd19iYXNlX21vbml0b3JfcmVmcmVzaCc7CmNvbnN0IEdXX0JBU0VfREFUQSA9ICdnd19iYXNlX21vbml0b3Jfc25hcHNob3QnOwpjb25zdCBHV19CQVNFX1VTRENfREFUQSA9ICdnd19iYXNlX21vbml0b3JfdXNkY19zbmFwc2hvdCc7CmNvbnN0IEdXX0JBU0VfVVNEQ19BRERSRVNTID0gJzB4ODMzNTg5ZkNENmVEYjZFMDhmNGM3QzMyRDRmNzFiNTRiZEEwMjkxMyc7CgpyZWdpc3Rlcl9hY3RpdmF0aW9uX2hvb2soX19GSUxFX18sICdnd19iYXNlX21vbml0b3JfYWN0aXZhdGUnKTsKcmVnaXN0ZXJfZGVhY3RpdmF0aW9uX2hvb2soX19GSUxFX18sICdnd19iYXNlX21vbml0b3JfZGVhY3RpdmF0ZScpOwphZGRfYWN0aW9uKEdXX0JBU0VfQ1JPTiwgJ2d3X2Jhc2VfbW9uaXRvcl9yZWZyZXNoJyk7CmFkZF9hY3Rpb24oR1dfQkFTRV9DUk9OLCAnZ3dfYmFzZV9tb25pdG9yX3JlZnJlc2hfdXNkYycsIDUpOwphZGRfYWN0aW9uKCdpbml0Jywgc3RhdGljIGZ1bmN0aW9uICgpIHsKICAgIGFkZF9zaG9ydGNvZGUoJ2d1ZW50ZXJ3aWVzdG5lcl9iYXNlX21vbml0b3InLCAnZ3dfYmFzZV9tb25pdG9yX3JlbmRlcicpOwp9KTsKCmZ1bmN0aW9uIGd3X2Jhc2VfbW9uaXRvcl9hY3RpdmF0ZSgpIHsKICAgIGlmICghd3BfbmV4dF9zY2hlZHVsZWQoR1dfQkFTRV9DUk9OKSkgewogICAgICAgIHdwX3NjaGVkdWxlX2V2ZW50KHRpbWUoKSwgJ2RhaWx5JywgR1dfQkFTRV9DUk9OKTsKICAgIH0KfQoKZnVuY3Rpb24gZ3dfYmFzZV9tb25pdG9yX2RlYWN0aXZhdGUoKSB7CiAgICB3cF9jbGVhcl9zY2hlZHVsZWRfaG9vayhHV19CQVNFX0NST04pOwp9CgpmdW5jdGlvbiBnd19iYXNlX21vbml0b3JfcmVmcmVzaF91c2RjKCkgewogICAgJGRheSA9IGdtZGF0ZSgnWS1tLWQnKTsKICAgICRzYW1wbGVzID0gZ2V0X29wdGlvbihHV19CQVNFX1VTRENfREFUQSwgW10pOwogICAgaWYgKGlzc2V0KCRzYW1wbGVzWyRkYXldKSkgewogICAgICAgIHJldHVybjsKICAgIH0KCiAgICAkcmVzcG9uc2UgPSB3cF9zYWZlX3JlbW90ZV9wb3N0KCdodHRwczovL21haW5uZXQuYmFzZS5vcmcnLCBbCiAgICAgICAgJ3RpbWVvdXQnID0+IDEyLAogICAgICAgICdyZWRpcmVjdGlvbicgPT4gMCwKICAgICAgICAnbGltaXRfcmVzcG9uc2Vfc2l6ZScgPT4gODE5MiwKICAgICAgICAnaGVhZGVycycgPT4gWydDb250ZW50LVR5cGUnID0+ICdhcHBsaWNhdGlvbi9qc29uJ10sCiAgICAgICAgJ2JvZHknID0+IHdwX2pzb25fZW5jb2RlKFsKICAgICAgICAgICAgJ2pzb25ycGMnID0+ICcyLjAnLAogICAgICAgICAgICAnaWQnID0+IDEsCiAgICAgICAgICAgICdtZXRob2QnID0+ICdldGhfY2FsbCcsCiAgICAgICAgICAgIC8vIEVSQy0yMCB0b3RhbFN1cHBseSgpLCByZWFkIGF0IHRoZSBmaW5hbGl6ZWQgQmFzZSBibG9jay4KICAgICAgICAgICAgJ3BhcmFtcycgPT4gW1sndG8nID0+IEdXX0JBU0VfVVNEQ19BRERSRVNTLCAnZGF0YScgPT4gJzB4MTgxNjBkZGQnXSwgJ2ZpbmFsaXplZCddLAogICAgICAgIF0pLAogICAgXSk7CiAgICBpZiAoaXNfd3BfZXJyb3IoJHJlc3BvbnNlKSB8fCAoaW50KSB3cF9yZW1vdGVfcmV0cmlldmVfcmVzcG9uc2VfY29kZSgkcmVzcG9uc2UpICE9PSAyMDApIHsKICAgICAgICByZXR1cm47CiAgICB9CiAgICAkcGF5bG9hZCA9IGpzb25fZGVjb2RlKHdwX3JlbW90ZV9yZXRyaWV2ZV9ib2R5KCRyZXNwb25zZSksIHRydWUpOwogICAgJHJlc3VsdCA9ICRwYXlsb2FkWydyZXN1bHQnXSA/PyBudWxsOwogICAgaWYgKCFpc19zdHJpbmcoJHJlc3VsdCkgfHwgIXByZWdfbWF0Y2goJy9eMHhbMC05YS1mXXs2NH0kL2lEJywgJHJlc3VsdCkpIHsKICAgICAgICByZXR1cm47CiAgICB9CgogICAgJHNhbXBsZXMgPSBnZXRfb3B0aW9uKEdXX0JBU0VfVVNEQ19EQVRBLCBbXSk7CiAgICAkc2FtcGxlc1skZGF5XSA9IGhleGRlYyhzdWJzdHIoJHJlc3VsdCwgMikpIC8gMWU2OwogICAga3NvcnQoJHNhbXBsZXMpOwogICAgdXBkYXRlX29wdGlvbihHV19CQVNFX1VTRENfREFUQSwgYXJyYXlfc2xpY2UoJHNhbXBsZXMsIC0zMCwgbnVsbCwgdHJ1ZSksIGZhbHNlKTsKfQoKZnVuY3Rpb24gZ3dfYmFzZV9tb25pdG9yX3JlZnJlc2goKSB7CiAgICAkcmVzcG9uc2UgPSB3cF9zYWZlX3JlbW90ZV9nZXQoJ2h0dHBzOi8vYXBpLmdyb3d0aGVwaWUuY29tL3YxL2Z1bmRhbWVudGFscy5qc29uJywgWwogICAgICAgICd0aW1lb3V0JyA9PiAyMCwKICAgICAgICAnbGltaXRfcmVzcG9uc2Vfc2l6ZScgPT4gMTYgKiBNQl9JTl9CWVRFUywKICAgIF0pOwogICAgaWYgKGlzX3dwX2Vycm9yKCRyZXNwb25zZSkgfHwgd3BfcmVtb3RlX3JldHJpZXZlX3Jlc3BvbnNlX2NvZGUoJHJlc3BvbnNlKSAhPT0gMjAwKSB7CiAgICAgICAgcmV0dXJuOwogICAgfQoKICAgICRyb3dzID0ganNvbl9kZWNvZGUod3BfcmVtb3RlX3JldHJpZXZlX2JvZHkoJHJlc3BvbnNlKSwgdHJ1ZSk7CiAgICBpZiAoIWlzX2FycmF5KCRyb3dzKSkgewogICAgICAgIHJldHVybjsKICAgIH0KCiAgICAkdG9kYXkgPSBuZXcgRGF0ZVRpbWVJbW11dGFibGUoJ3RvZGF5JywgbmV3IERhdGVUaW1lWm9uZSgnVVRDJykpOwogICAgJG9sZGVzdCA9ICR0b2RheS0+bW9kaWZ5KCctOTAgZGF5cycpLT5mb3JtYXQoJ1ktbS1kJyk7CiAgICAkdG9kYXlfa2V5ID0gJHRvZGF5LT5mb3JtYXQoJ1ktbS1kJyk7CiAgICAkc2VyaWVzID0gWyd0eGNvdW50JyA9PiBbXSwgJ2RhYScgPT4gW10sICd0eGNvc3RzX21lZGlhbl91c2QnID0+IFtdXTsKICAgIGZvcmVhY2ggKCRyb3dzIGFzICRyb3cpIHsKICAgICAgICBpZiAoIWlzX2FycmF5KCRyb3cpIHx8ICgkcm93WydvcmlnaW5fa2V5J10gPz8gJycpICE9PSAnYmFzZScpIHsKICAgICAgICAgICAgY29udGludWU7CiAgICAgICAgfQogICAgICAgICRtZXRyaWMgPSAkcm93WydtZXRyaWNfa2V5J10gPz8gJyc7CiAgICAgICAgJGRheSA9ICRyb3dbJ2RhdGUnXSA/PyAnJzsKICAgICAgICAkdmFsdWUgPSAkcm93Wyd2YWx1ZSddID8/IG51bGw7CiAgICAgICAgaWYgKCFpc19zdHJpbmcoJG1ldHJpYykgfHwgIWlzc2V0KCRzZXJpZXNbJG1ldHJpY10pIHx8ICFpc19zdHJpbmcoJGRheSkKICAgICAgICAgICAgfHwgIXByZWdfbWF0Y2goJy9eXGR7NH0tXGR7Mn0tXGR7Mn0kL0QnLCAkZGF5KQogICAgICAgICAgICB8fCAkZGF5IDwgJG9sZGVzdCB8fCAkZGF5ID49ICR0b2RheV9rZXkKICAgICAgICAgICAgfHwgIWlzX251bWVyaWMoJHZhbHVlKSB8fCAhaXNfZmluaXRlKChmbG9hdCkgJHZhbHVlKSB8fCAkdmFsdWUgPCAwKSB7CiAgICAgICAgICAgIGNvbnRpbnVlOwogICAgICAgIH0KICAgICAgICAkc2VyaWVzWyRtZXRyaWNdWyRkYXldID0gKGZsb2F0KSAkdmFsdWU7CiAgICB9CgogICAgJGxhdGVzdCA9IGdldF9vcHRpb24oR1dfQkFTRV9EQVRBLCBbXSk7CiAgICBmb3JlYWNoICgkc2VyaWVzIGFzICRtZXRyaWMgPT4gJHZhbHVlcykgewogICAgICAgIGlmICghJHZhbHVlcykgewogICAgICAgICAgICBjb250aW51ZTsKICAgICAgICB9CiAgICAgICAgJG1lcmdlZCA9IGFycmF5X3JlcGxhY2UoJGxhdGVzdFskbWV0cmljXSA/PyBbXSwgJHZhbHVlcyk7CiAgICAgICAga3NvcnQoJG1lcmdlZCk7CiAgICAgICAgJGxhdGVzdFskbWV0cmljXSA9IGFycmF5X3NsaWNlKCRtZXJnZWQsIC05MCwgbnVsbCwgdHJ1ZSk7CiAgICB9CiAgICBpZiAoJGxhdGVzdCkgewogICAgICAgIHVwZGF0ZV9vcHRpb24oR1dfQkFTRV9EQVRBLCAkbGF0ZXN0LCBmYWxzZSk7CiAgICB9Cn0KCmZ1bmN0aW9uIGd3X2Jhc2VfbW9uaXRvcl9yZW5kZXIoJGF0dHJpYnV0ZXMgPSBbXSwgJGNvbnRlbnQgPSBudWxsKSB7CiAgICAkaW50cm8gPSB0cmltKHdwX3N0cmlwX2FsbF90YWdzKChzdHJpbmcpICRjb250ZW50KSk7CiAgICAkZGF0YSA9IGdldF9vcHRpb24oR1dfQkFTRV9EQVRBLCBbXSk7CiAgICAkdHJhbnNhY3Rpb25zID0gJGRhdGFbJ3R4Y291bnQnXSA/PyBbXTsKICAgIGlmICghJHRyYW5zYWN0aW9ucykgewogICAgICAgIHJldHVybiAnPHNlY3Rpb24gYXJpYS1sYWJlbD0iQmFzZSBOZXR3b3JrIE1vbml0b3IiPjxoMj5CYXNlIE5ldHdvcmsgTW9uaXRvcjwvaDI+JwogICAgICAgICAgICAuICgkaW50cm8gIT09ICcnID8gJzxwPicgLiBlc2NfaHRtbCgkaW50cm8pIC4gJzwvcD4nIDogJycpCiAgICAgICAgICAgIC4gJzxwPkRpZSBCYXNlLU5ldHp3ZXJrZGF0ZW4gc2luZCBkZXJ6ZWl0IG5vY2ggbmljaHQgdmVyZsO8Z2Jhci48L3A+PC9zZWN0aW9uPic7CiAgICB9CgogICAgJHV0YyA9IG5ldyBEYXRlVGltZVpvbmUoJ1VUQycpOwogICAgJGRheSA9IG5ldyBEYXRlVGltZUltbXV0YWJsZShhcnJheV9rZXlfbGFzdCgkdHJhbnNhY3Rpb25zKSwgJHV0Yyk7CiAgICAkdmFsdWVzID0gW107CiAgICBmb3IgKCRvZmZzZXQgPSAyOTsgJG9mZnNldCA+PSAwOyAtLSRvZmZzZXQpIHsKICAgICAgICAka2V5ID0gJGRheS0+bW9kaWZ5KCIteyRvZmZzZXR9IGRheXMiKS0+Zm9ybWF0KCdZLW0tZCcpOwogICAgICAgICR2YWx1ZXNbJGtleV0gPSAkdHJhbnNhY3Rpb25zWyRrZXldID8/IG51bGw7CiAgICB9CiAgICAkbWF4aW11bSA9IG1heCgxLCBtYXgoJHZhbHVlcykpOwogICAgJHJlY2VudCA9IGFycmF5X3NsaWNlKCR2YWx1ZXMsIC03KTsKICAgICRwcmV2aW91cyA9IGFycmF5X3NsaWNlKCR2YWx1ZXMsIC0xNCwgNyk7CiAgICAkY2hhbmdlID0gbnVsbDsKICAgIGlmICghaW5fYXJyYXkobnVsbCwgJHJlY2VudCwgdHJ1ZSkgJiYgIWluX2FycmF5KG51bGwsICRwcmV2aW91cywgdHJ1ZSkgJiYgYXJyYXlfc3VtKCRwcmV2aW91cykgPiAwKSB7CiAgICAgICAgJGNoYW5nZSA9IChhcnJheV9zdW0oJHJlY2VudCkgLyBhcnJheV9zdW0oJHByZXZpb3VzKSAtIDEpICogMTAwOwogICAgfQogICAgJGNhcmRzID0gWwogICAgICAgICd0eGNvdW50JyA9PiBbJ1RyYW5zYWt0aW9uZW4nLCAwLCAnJ10sCiAgICAgICAgJ2RhYScgPT4gWydBa3RpdmUgQWJzZW5kZXJhZHJlc3NlbicsIDAsICcnXSwKICAgICAgICAndHhjb3N0c19tZWRpYW5fdXNkJyA9PiBbJ01lZGlhbmUgVHJhbnNha3Rpb25zZ2Viw7xocicsIDYsICcgVVMtRG9sbGFyJ10sCiAgICBdOwogICAgJGRheV9rZXkgPSAkZGF5LT5mb3JtYXQoJ1ktbS1kJyk7CiAgICAkc3RhbGUgPSAkZGF5IDwgKG5ldyBEYXRlVGltZUltbXV0YWJsZSgndG9kYXknLCAkdXRjKSktPm1vZGlmeSgnLTMgZGF5cycpOwogICAgb2Jfc3RhcnQoKTsKICAgID8+CiAgICA8c2VjdGlvbiBhcmlhLWxhYmVsPSJCYXNlIE5ldHdvcmsgTW9uaXRvciI+CiAgICAgICAgPGgyPkJhc2UgTmV0d29yayBNb25pdG9yPC9oMj4KICAgICAgICA8P3BocCBpZiAoJGludHJvICE9PSAnJykgOiA/PgogICAgICAgICAgICA8cD48P3BocCBlY2hvIGVzY19odG1sKCRpbnRybyk7ID8+PC9wPgogICAgICAgIDw/cGhwIGVuZGlmOyA/PgogICAgICAgIDxwPkRhdGVuc3RhbmQgPD9waHAgZWNobyBlc2NfaHRtbCgkZGF5LT5mb3JtYXQoJ2QubS5ZJykpOyA/PiAoVVRDKTw/cGhwIGVjaG8gJHN0YWxlID8gJyDCtyBsZXR6dGVyIHZlcmbDvGdiYXJlciBTdGFuZCcgOiAnJzsgPz48L3A+CiAgICAgICAgPGRsIHN0eWxlPSJkaXNwbGF5OmdyaWQ7Z3JpZC10ZW1wbGF0ZS1jb2x1bW5zOnJlcGVhdChhdXRvLWZpdCxtaW5tYXgoMTJyZW0sMWZyKSk7Z2FwOjFyZW0iPgogICAgICAgICAgICA8P3BocCBmb3JlYWNoICgkY2FyZHMgYXMgJG1ldHJpYyA9PiBbJGxhYmVsLCAkZGVjaW1hbHMsICR1bml0XSkgOiA/PgogICAgICAgICAgICAgICAgPD9waHAgJHZhbHVlID0gJGRhdGFbJG1ldHJpY11bJGRheV9rZXldID8/IG51bGw7ID8+CiAgICAgICAgICAgICAgICA8ZGl2IHN0eWxlPSJib3JkZXI6MXB4IHNvbGlkICM4Nzk0YTg7Ym9yZGVyLXJhZGl1czouNzVyZW07cGFkZGluZzoxcmVtIj4KICAgICAgICAgICAgICAgICAgICA8ZHQ+PD9waHAgZWNobyBlc2NfaHRtbCgkbGFiZWwpOyA/PjwvZHQ+CiAgICAgICAgICAgICAgICAgICAgPGRkIHN0eWxlPSJtYXJnaW46MDtmb250LXNpemU6MS4zNWVtO2ZvbnQtd2VpZ2h0OjcwMCI+CiAgICAgICAgICAgICAgICAgICAgICAgIDw/cGhwIGVjaG8gZXNjX2h0bWwoJHZhbHVlID09PSBudWxsID8gJ0tlaW5lIFRhZ2VzZGF0ZW4nIDogbnVtYmVyX2Zvcm1hdF9pMThuKCR2YWx1ZSwgJGRlY2ltYWxzKSAuICR1bml0KTsgPz4KICAgICAgICAgICAgICAgICAgICA8L2RkPgogICAgICAgICAgICAgICAgPC9kaXY+CiAgICAgICAgICAgIDw/cGhwIGVuZGZvcmVhY2g7ID8+CiAgICAgICAgPC9kbD4KICAgICAgICA8aDM+VHJhbnNha3Rpb25lbiBwcm8gVGFnPC9oMz4KICAgICAgICA8P3BocCBpZiAoJGNoYW5nZSAhPT0gbnVsbCkgOiA/PgogICAgICAgICAgICA8cD48P3BocCBlY2hvIGVzY19odG1sKCgkY2hhbmdlID4gMCA/ICcrJyA6ICcnKSAuIG51bWJlcl9mb3JtYXRfaTE4bigkY2hhbmdlLCAxKSk7ID8+ICUgaW4gZGVuIGxldHp0ZW4gc2llYmVuIFRhZ2VuIGRlcyBEaWFncmFtbXMgZ2VnZW7DvGJlciBkZW4gc2llYmVuIFRhZ2VuIGRhdm9yLjwvcD4KICAgICAgICA8P3BocCBlbmRpZjsgPz4KICAgICAgICA8ZGl2IGFyaWEtaGlkZGVuPSJ0cnVlIiBzdHlsZT0iZGlzcGxheTpncmlkO2dyaWQtdGVtcGxhdGUtY29sdW1uczpyZXBlYXQoMzAsbWlubWF4KDAsMWZyKSk7YWxpZ24taXRlbXM6ZW5kO2dhcDoycHg7aGVpZ2h0OjlyZW07Ym9yZGVyLWJvdHRvbToxcHggc29saWQgIzg3OTRhOCI+CiAgICAgICAgICAgIDw/cGhwIGZvcmVhY2ggKCR2YWx1ZXMgYXMgJGRhdGUgPT4gJHZhbHVlKSA6ID8+CiAgICAgICAgICAgICAgICA8P3BocCBpZiAoJHZhbHVlID09PSBudWxsKSA6ID8+CiAgICAgICAgICAgICAgICAgICAgPGRpdiB0aXRsZT0iPD9waHAgZWNobyBlc2NfYXR0cigkZGF0ZSAuICcgwrcgS2VpbmUgRGF0ZW4nKTsgPz4iIHN0eWxlPSJoZWlnaHQ6NXB4O2JvcmRlci1ib3R0b206MnB4IGRhc2hlZCAjODc5NGE4Ij48L2Rpdj4KICAgICAgICAgICAgICAgIDw/cGhwIGVsc2UgOiA/PgogICAgICAgICAgICAgICAgICAgIDxkaXYgdGl0bGU9Ijw/cGhwIGVjaG8gZXNjX2F0dHIoJGRhdGUgLiAnIMK3ICcgLiBudW1iZXJfZm9ybWF0X2kxOG4oJHZhbHVlKSk7ID8+IiBzdHlsZT0iYmFja2dyb3VuZDojMjU2M2ViO2JvcmRlci1yYWRpdXM6M3B4IDNweCAwIDA7bWluLWhlaWdodDoxcHg7aGVpZ2h0Ojw/cGhwIGVjaG8gZXNjX2F0dHIobnVtYmVyX2Zvcm1hdCgxMDAgKiAkdmFsdWUgLyAkbWF4aW11bSwgMywgJy4nLCAnJykpOyA/PiUiPjwvZGl2PgogICAgICAgICAgICAgICAgPD9waHAgZW5kaWY7ID8+CiAgICAgICAgICAgIDw/cGhwIGVuZGZvcmVhY2g7ID8+CiAgICAgICAgPC9kaXY+CiAgICAgICAgPHAgc3R5bGU9ImRpc3BsYXk6ZmxleDtqdXN0aWZ5LWNvbnRlbnQ6c3BhY2UtYmV0d2VlbiI+PHNwYW4+PD9waHAgZWNobyBlc2NfaHRtbCgkZGF5LT5tb2RpZnkoJy0yOSBkYXlzJyktPmZvcm1hdCgnZC5tLlknKSk7ID8+PC9zcGFuPjxzcGFuPjw/cGhwIGVjaG8gZXNjX2h0bWwoJGRheS0+Zm9ybWF0KCdkLm0uWScpKTsgPz48L3NwYW4+PC9wPgogICAgICAgIDxkZXRhaWxzPgogICAgICAgICAgICA8c3VtbWFyeT5UYWdlc3dlcnRlIGFscyBUYWJlbGxlIGFuc2VoZW48L3N1bW1hcnk+CiAgICAgICAgICAgIDx0YWJsZT4KICAgICAgICAgICAgICAgIDx0aGVhZD48dHI+PHRoIHNjb3BlPSJjb2wiPkRhdHVtIChVVEMpPC90aD48dGggc2NvcGU9ImNvbCI+VHJhbnNha3Rpb25lbjwvdGg+PC90cj48L3RoZWFkPgogICAgICAgICAgICAgICAgPHRib2R5PgogICAgICAgICAgICAgICAgICAgIDw/cGhwIGZvcmVhY2ggKGFycmF5X3JldmVyc2UoJHZhbHVlcywgdHJ1ZSkgYXMgJGRhdGUgPT4gJHZhbHVlKSA6ID8+CiAgICAgICAgICAgICAgICAgICAgICAgIDx0cj48dGggc2NvcGU9InJvdyI+PD9waHAgZWNobyBlc2NfaHRtbCgkZGF0ZSk7ID8+PC90aD48dGQ+PD9waHAgZWNobyBlc2NfaHRtbCgkdmFsdWUgPT09IG51bGwgPyAnS2VpbmUgRGF0ZW4nIDogbnVtYmVyX2Zvcm1hdF9pMThuKCR2YWx1ZSkpOyA/PjwvdGQ+PC90cj4KICAgICAgICAgICAgICAgICAgICA8P3BocCBlbmRmb3JlYWNoOyA/PgogICAgICAgICAgICAgICAgPC90Ym9keT4KICAgICAgICAgICAgPC90YWJsZT4KICAgICAgICA8L2RldGFpbHM+CiAgICAgICAgPHA+PHNtYWxsPlF1ZWxsZSA8YSBocmVmPSJodHRwczovL3d3dy5ncm93dGhlcGllLmNvbS9jaGFpbnMvYmFzZSI+Z3Jvd3RoZXBpZTwvYT4gwrcgPGEgaHJlZj0iaHR0cHM6Ly9jcmVhdGl2ZWNvbW1vbnMub3JnL2xpY2Vuc2VzL2J5LzQuMC8iPkNDIEJZIDQuMDwvYT4uIEF1c3dhaGwgdW5kIFdvY2hlbnZlcmdsZWljaCB2b24gR3VlbnRlcldpZXN0bmVyLmNvbS48L3NtYWxsPjwvcD4KICAgICAgICA8P3BocCBnd19iYXNlX21vbml0b3JfcmVuZGVyX3VzZGMoKTsgPz4KICAgIDwvc2VjdGlvbj4KICAgIDw/cGhwCiAgICByZXR1cm4gb2JfZ2V0X2NsZWFuKCk7Cn0KCmZ1bmN0aW9uIGd3X2Jhc2VfbW9uaXRvcl9yZW5kZXJfdXNkYygpIHsKICAgICRzYW1wbGVzID0gZ2V0X29wdGlvbihHV19CQVNFX1VTRENfREFUQSwgW10pOwogICAgPz4KICAgIDxkaXYgc3R5bGU9ImJvcmRlci10b3A6MXB4IHNvbGlkICM4Nzk0YTg7bWFyZ2luLXRvcDoycmVtO3BhZGRpbmctdG9wOjEuNXJlbSI+CiAgICAgICAgPGgzPlVTREMgYXVmIEJhc2U8L2gzPgogICAgICAgIDw/cGhwIGlmICghJHNhbXBsZXMpIDogPz4KICAgICAgICAgICAgPHA+RGVyIGVyc3RlIFRhZ2Vzd2VydCBpc3Qgbm9jaCBuaWNodCB2ZXJmw7xnYmFyLjwvcD4KICAgICAgICA8P3BocCBlbHNlIDogPz4KICAgICAgICAgICAgPD9waHAKICAgICAgICAgICAgJGRhdGUgPSBuZXcgRGF0ZVRpbWVJbW11dGFibGUoYXJyYXlfa2V5X2xhc3QoJHNhbXBsZXMpLCBuZXcgRGF0ZVRpbWVab25lKCdVVEMnKSk7CiAgICAgICAgICAgICRhbW91bnQgPSAkc2FtcGxlc1skZGF0ZS0+Zm9ybWF0KCdZLW0tZCcpXTsKICAgICAgICAgICAgJHdlZWtfYWdvID0gJHNhbXBsZXNbJGRhdGUtPm1vZGlmeSgnLTcgZGF5cycpLT5mb3JtYXQoJ1ktbS1kJyldID8/IG51bGw7CiAgICAgICAgICAgICRzaW5jZSA9ICRkYXRlLT5tb2RpZnkoJy0yOSBkYXlzJyktPmZvcm1hdCgnWS1tLWQnKTsKICAgICAgICAgICAgJHZpc2libGUgPSBhcnJheV9maWx0ZXIoJHNhbXBsZXMsIHN0YXRpYyBmdW5jdGlvbiAoJGRheSkgdXNlICgkc2luY2UpIHsKICAgICAgICAgICAgICAgIHJldHVybiAkZGF5ID49ICRzaW5jZTsKICAgICAgICAgICAgfSwgQVJSQVlfRklMVEVSX1VTRV9LRVkpOwogICAgICAgICAgICAkcGVhayA9IG1heCgxLCBtYXgoJHZpc2libGUpKTsKICAgICAgICAgICAgPz4KICAgICAgICAgICAgPHA+PHN0cm9uZz48P3BocCBlY2hvIGVzY19odG1sKG51bWJlcl9mb3JtYXRfaTE4bigkYW1vdW50KSk7ID8+IFVTREM8L3N0cm9uZz4gwrcgTWVzc3VuZyB2b20gPD9waHAgZWNobyBlc2NfaHRtbCgkZGF0ZS0+Zm9ybWF0KCdkLm0uWScpKTsgPz4gKFVUQyk8L3A+CiAgICAgICAgICAgIDw/cGhwIGlmICgkd2Vla19hZ28gIT09IG51bGwgJiYgJHdlZWtfYWdvID4gMCkgOiA/PgogICAgICAgICAgICAgICAgPD9waHAgJGNoYW5nZSA9IDEwMCAqICgkYW1vdW50IC8gJHdlZWtfYWdvIC0gMSk7ID8+CiAgICAgICAgICAgICAgICA8cD48P3BocCBlY2hvIGVzY19odG1sKCgkY2hhbmdlID4gMCA/ICcrJyA6ICcnKSAuIG51bWJlcl9mb3JtYXRfaTE4bigkY2hhbmdlLCAyKSk7ID8+ICUgZ2VnZW7DvGJlciBkZXIgTWVzc3VuZyB2b3Igc2llYmVuIFRhZ2VuLjwvcD4KICAgICAgICAgICAgPD9waHAgZW5kaWY7ID8+CiAgICAgICAgICAgIDw/cGhwIGlmIChjb3VudCgkdmlzaWJsZSkgPiAxKSA6ID8+CiAgICAgICAgICAgICAgICA8ZGV0YWlscyBvcGVuPgogICAgICAgICAgICAgICAgICAgIDxzdW1tYXJ5PlRhZ2VzbWVzc3VuZ2VuIHp1bSBVU0RDLUJlc3RhbmQ8L3N1bW1hcnk+CiAgICAgICAgICAgICAgICAgICAgPHRhYmxlPgogICAgICAgICAgICAgICAgICAgICAgICA8dGhlYWQ+PHRyPjx0aCBzY29wZT0iY29sIj5EYXR1bSAoVVRDKTwvdGg+PHRoIHNjb3BlPSJjb2wiPkJlc3RhbmQgKFVTREMpPC90aD48L3RyPjwvdGhlYWQ+CiAgICAgICAgICAgICAgICAgICAgICAgIDx0Ym9keT4KICAgICAgICAgICAgICAgICAgICAgICAgICAgIDw/cGhwIGZvcmVhY2ggKGFycmF5X3JldmVyc2UoJHZpc2libGUsIHRydWUpIGFzICRkYXkgPT4gJHZhbHVlKSA6ID8+CiAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgPHRyPgogICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICA8dGggc2NvcGU9InJvdyI+PD9waHAgZWNobyBlc2NfaHRtbCgkZGF5KTsgPz48L3RoPgogICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICA8dGQ+CiAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICA8P3BocCBlY2hvIGVzY19odG1sKG51bWJlcl9mb3JtYXRfaTE4bigkdmFsdWUpKTsgPz4KICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgIDxzcGFuIGFyaWEtaGlkZGVuPSJ0cnVlIiBzdHlsZT0iZGlzcGxheTpibG9jazt3aWR0aDo8P3BocCBlY2hvIGVzY19hdHRyKG51bWJlcl9mb3JtYXQoMTAwICogJHZhbHVlIC8gJHBlYWssIDMsICcuJywgJycpKTsgPz4lO2hlaWdodDouM3JlbTtiYWNrZ3JvdW5kOiMyNTYzZWIiPjwvc3Bhbj4KICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgPC90ZD4KICAgICAgICAgICAgICAgICAgICAgICAgICAgICAgICA8L3RyPgogICAgICAgICAgICAgICAgICAgICAgICAgICAgPD9waHAgZW5kZm9yZWFjaDsgPz4KICAgICAgICAgICAgICAgICAgICAgICAgPC90Ym9keT4KICAgICAgICAgICAgICAgICAgICA8L3RhYmxlPgogICAgICAgICAgICAgICAgPC9kZXRhaWxzPgogICAgICAgICAgICA8P3BocCBlbmRpZjsgPz4KICAgICAgICA8P3BocCBlbmRpZjsgPz4KICAgICAgICA8cD48c21hbGw+UXVlbGxlOiA8YSBocmVmPSJodHRwczovL2Jhc2VzY2FuLm9yZy90b2tlbi88P3BocCBlY2hvIGVzY19hdHRyKEdXX0JBU0VfVVNEQ19BRERSRVNTKTsgPz4iPkNpcmNsZXMgbmF0aXZlciBVU0RDLVZlcnRyYWcgYXVmIEJhc2U8L2E+LiBBbmdlemVpZ3Qgd2lyZCBkaWUgYXVzZ2VnZWJlbmUgVG9rZW5tZW5nZS4gRGllIE1lc3NyZWloZSBiZWdpbm50IG1pdCBkZW0gZXJzdGVuIGVyZm9sZ3JlaWNoZW4gQWJydWYuPC9zbWFsbD48L3A+CiAgICA8L2Rpdj4KICAgIDw/cGhwCn0K
*/

// v1.2.1: failure timestamps and deduplicated hourly retry; cached samples are retained.
add_action('gw_base_retry_usdc', 'gw_base_monitor_refresh_usdc');
add_action('gw_base_retry_network', 'gw_base_monitor_refresh');
function gw_base_monitor_failure($source) {
    update_option('gw_base_error_' . $source, time(), false);
    $hook = 'gw_base_retry_' . $source;
    if (!wp_next_scheduled($hook)) { wp_schedule_single_event(time() + HOUR_IN_SECONDS, $hook); }
}
/* Change and verification record, 14 December 2026:
1.2.0: Dark USDC panel, signed red/green comparisons at exact UTC offsets 7/30/90 days.
History retention raised from 30 to 180 successful daily samples. No historical estimates.
SVG line chart: period buttons, pointer readout, keyboard/touch range selector, gaps unconnected.
Native details table, Circle source and growthepie CC BY 4.0 attribution preserved.
Daily WP-Cron schedule repairs itself if absent. No additional libraries or paid plugins.
1.2.1: HTTP/JSON/RPC failures retain snapshots, record failure time, schedule hourly retry.
Verified live: WordPress save success, 7/30/90 controls, keyboard Home selects first sample,
11 table rows preserved, mobile panel at 390px: clientWidth=333 and scrollWidth=333,
negative comparison rgb(251,113,133). Missing 30/90-day references show unavailable.
Limits: actual upstream outage and next daily cron execution have not been induced/observed.
WP-Cron depends on site requests unless the host runs an external cron.
Rollback: decode the Base64 v1.1.0 backup comment above and replace this file.
*/

/* Final UI check: native network details table opens and retains 30 daily rows.
Signed color styling also applied to the network weekly comparison. */
