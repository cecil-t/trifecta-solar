<?php
/**
 * Production explainer handout (ExplainerController::production): how production is estimated,
 * the published loss defaults, what measured systems show, and why another quote can show more
 * production. Generic wording with public sources; the loss settings and company details come
 * from Sales rates.
 *
 * @var string $model       'detailed' or 'pvwatts'
 * @var float  $other       other system losses (%)
 * @var float  $optimizer   optimizer loss (%)
 * @var float  $samAdjust   extra loss on SAM's detailed model (%)
 * @var float  $degradation module degradation when the catalog has none (% a year)
 * @var array  $company     name, address, phone, email, website, hic
 * @var string $back
 */
$pc = static fn (float $v): string => rtrim(rtrim(number_format($v, 1), '0'), '.') . '%';
// PVWatts' published loss categories and defaults (percent), from the PVWatts help [1]
$lab = ['Soiling' => 2, 'Shading' => 3, 'Snow' => 0, 'Mismatch' => 2, 'Wiring' => 2, 'Connections' => 0.5,
	'Light-induced degradation' => 1.5, 'Nameplate rating' => 1, 'Age' => 0, 'Availability' => 3];
$what = [
	'Soiling' => 'Dust, pollen and bird droppings on the glass',
	'Shading' => 'Trees, chimneys and other obstructions',
	'Snow' => 'Snow covering the panels',
	'Mismatch' => 'Panels in a string that differ slightly from each other',
	'Wiring' => 'Resistance in the wires',
	'Connections' => 'Resistance in the connectors',
	'Light-induced degradation' => 'Output panels lose in their first months in the sun',
	'Nameplate rating' => 'Panels testing slightly below their label',
	'Age' => 'Wear over the years (modeled separately, year by year)',
	'Availability' => 'Time the system is off: outages, repairs, utility work',
];
$combine = static function (array $losses): float {
	$keep = 1.0;
	foreach ($losses as $l) {
		$keep *= 1 - $l / 100;
	}
	return (1 - $keep) * 100;
};
$labTotal = $combine($lab);
$labSum = (float) array_sum($lab);
$labNoShade = $combine(array_diff_key($lab, ['Shading' => true]));
$labMicro = $combine(array_diff_key($lab, ['Shading' => true, 'Mismatch' => true]));
// OpenSolar's SAM defaults for a microinverter system, from its help center [11]: soiling 5%, DC wiring 0.1%, mismatch 0%
$osMicro = $combine([5, 0.1]);
$more = static fn (float $theirs, float $ours): float => ((1 - $theirs / 100) / (1 - $ours / 100) - 1) * 100;
$contact = array_filter([trim((string) preg_replace('/\s*\R\s*/', ', ', $company['address'])), $company['phone'], $company['email'], $company['website']]);
?>
<div class="sheet-tools no-print">
	<a href="<?= e($back) ?>" class="back">&larr; Back</a>
	<div class="sheet-tools-actions">
		<button type="button" class="btn btn-primary btn-small" data-print>Print or save as PDF</button>
	</div>
</div>

<header class="sheet-head">
	<img src="<?= asset('assets/img/logo-horizontal.png') ?>" alt="<?= e($company['name'] ?: 'Trifecta Solar') ?>" width="143" height="42">
	<div class="sheet-title">
		<div class="sheet-kicker">Production explainer</div>
		<h1>How we estimate solar production</h1>
	</div>
</header>

<div class="explain">
	<section class="sheet-sec">
		<h2>The short version</h2>
		<ul>
			<li>A production estimate is a forecast: the sunlight a typical year brings to your roof, run through a model of the panels and inverters, minus the everyday losses every real system has.</li>
			<li>We use the models and weather data published by the U.S. Department of Energy's National Laboratory of the Rockies (NLR, called NREL until December 2025 [13]), and the loss values that laboratory publishes as its defaults [1].</li>
			<li>Two quotes for the same size system can differ by 10% or more in estimated production purely from the assumptions behind them. A higher estimate does not make the panels produce more. The size (kW DC), the panel and inverter models and the roof are what make the power.</li>
		</ul>
	</section>

	<section class="sheet-sec">
		<div class="sheet-keep">
			<h2>What "system losses" are</h2>
			<p>Every model needs a percentage for the losses it does not calculate itself. The laboratory's PVWatts calculator publishes these defaults [1][2]. Heat and inverter efficiency are calculated separately, not part of this percentage [1].</p>
			<table class="sheet-table">
				<thead><tr><th>Loss</th><th>What it covers</th><th class="num">Lab default</th></tr></thead>
				<tbody>
					<?php foreach ($lab as $name => $v): ?>
						<tr><td><?= e($name) ?></td><td><?= e($what[$name]) ?></td><td class="num"><?= e($pc((float) $v)) ?></td></tr>
					<?php endforeach; ?>
				</tbody>
				<tfoot><tr><td>Total</td><td>Each loss applies to what is left after the others, so the total is a little under the <?= e($pc($labSum)) ?> sum</td><td class="num"><?= e($pc($labTotal)) ?></td></tr></tfoot>
			</table>
		</div>
		<p>We set shading for each array separately, so the comparable figure is the lab's total without its 3% shading: <strong><?= e($pc($labNoShade)) ?></strong>. For microinverters and optimizers, the laboratory's guidance drops the mismatch loss [3], which gives <strong><?= e($pc($labMicro)) ?></strong>. California's building-code solar calculations also use a 14% total [5]. Our setting is <strong><?= e($pc($other)) ?></strong><?php if ($other > $labNoShade): ?>, about <?= e(rtrim(rtrim(number_format($other - $labNoShade, 1), '0'), '.')) ?> points more than the laboratory's defaults without shading (<?= e(rtrim(rtrim(number_format($other - $labMicro, 1), '0'), '.')) ?> more than its figure for microinverters and optimizers, since we use the same setting for every system). The difference is a margin for sites that do worse than the defaults, not a shading allowance<?php endif; ?>. Each array's shading is applied on top.</p>
	</section>

	<section class="sheet-sec">
		<h2>How we model your system</h2>
		<table class="sheet-table">
			<tbody>
				<tr><th>Weather</th><td>A typical meteorological year for your site from the National Solar Radiation Database (NSRDB), built from many years of satellite measurements [6].</td></tr>
				<tr><th>Model</th><td><?= $model === 'pvwatts' ? 'PVWatts, with the System Advisor Model (SAM) detailed model as a check' : 'The System Advisor Model (SAM) detailed model, with PVWatts as a check' ?> [7]. The detailed model uses the panel and inverter makers' certified performance data from the California Energy Commission (CEC) equipment lists.</td></tr>
				<tr><th>Kept current</th><td>We use the latest models and weather data, and our process updates them within a few weeks of a new model or weather data release from the laboratory.</td></tr>
				<tr><th>Heat and inverter</th><td>Calculated hour by hour: panels make less power when hot, and each inverter converts at its CEC-rated efficiency, including any time the panels make more power than it can pass (clipping).</td></tr>
				<tr><th>Shading</th><td>Set for each array from the site assessment. Trees near the arrays are modeled from their size and position, hour by hour through the typical year.</td></tr>
				<tr><th>System losses</th><td><?= e($pc($other)) ?> for the other losses in the table above (soiling, mismatch, wiring, connections, light-induced degradation, nameplate rating and availability)<?= $optimizer > 0 ? '. Optimizers add ' . e($pc($optimizer)) . ' for their own power conversion (about ' . e($pc(100 - $optimizer)) . ' efficient): a separate loss from mismatch, which optimizers remove but our setting still counts. A microinverter\'s conversion is part of its CEC-rated efficiency' : '' ?><?= $samAdjust > 0 ? '. The detailed model also takes a ' . e($pc($samAdjust)) . ' calibration' : '' ?>.</td></tr>
				<tr><th>Snow</th><td>Not modeled. The laboratory's typical-year weather files do not include snowfall or snow depth, and there is no standard published data on how long snow stays on panels. Models that estimate snow cover need snow-depth records these files do not have, so most estimates count no snow loss; the laboratory's own PVWatts default for snow is 0% [1]. In our area, snow mainly trims December to February, the lowest-production months.</td></tr>
				<tr><th>Over the years</th><td>The estimate is year one. Panels then lose about <?= e($pc($degradation)) ?> a year, or what the panel's own performance warranty states, which is generally 0.5% a year or less for modern panels.</td></tr>
			</tbody>
		</table>
	</section>

	<section class="sheet-sec">
		<h2>What measured systems show</h2>
		<ul>
			<li><strong>The national laboratory's PV fleet study</strong> (2024, 1,128 systems, mostly commercial and utility size) compared metered output with a PVWatts model of each system. Even after accounting for soiling, snow, downtime and age, the typical system produced about 5% less than modeled. Typical downtime was about 1% of the time, but one system in ten was down 5% or more, and soiling losses typically ran 2 to 3% [4].</li>
			<li><strong>kWh Analytics' Solar Generation Index</strong>, an industry study of commercial and utility projects, found operating systems produced 5 to 13% less than their financing estimates from 2011 to 2020 [8], and 6.3% less on average from 2016 to 2019 after adjusting for weather [9]. The engineering firm DNV has reported a 3 to 5% overestimation bias in production forecasts, also after adjusting for weather [9].</li>
		</ul>
		<p>The lesson across these studies: estimates built on the laboratory's default losses are not padded. If anything, real systems tend to come in a little under them.</p>
	</section>

	<section class="sheet-sec">
		<h2>Why another quote may show more production</h2>
		<p>Many installers quote with OpenSolar, Solargraf, Aurora or other design tools. Some run the laboratory's PVWatts or SAM models and some have their own engines, but all depend on the same kinds of inputs, and each company chooses its own settings [10][12][14][15]. We will use OpenSolar as the comparison here. A few settings move the number most:</p>
		<ul>
			<li><strong>Lower system losses.</strong> OpenSolar's help center lists these defaults for its SAM engine on a microinverter system: soiling 5%, DC wiring 0.1% and mismatch 0% [11]. It lists no allowance for availability, light-induced degradation or nameplate rating, which the laboratory counts at 5.4% together [1]. That works out to about <?= e($pc($osMicro)) ?> before shading. Against the laboratory's own figure for a microinverter system (<?= e($pc($labMicro)) ?>), that shows about <strong><?= e($pc($more($osMicro, $labMicro))) ?> more production</strong> for the same system; against our <?= e($pc($other)) ?>, about <strong><?= e($pc($more($osMicro, $other))) ?> more</strong>.</li>
			<li><strong>A performance adjustment.</strong> OpenSolar has a company-wide "Performance Adjustment" setting that scales every estimate up or down [12]. Its proposals print it among the assumptions.</li>
			<li><strong>Older weather data or software.</strong> Weather files differ by source and year, and individual months can differ by 10% or more between files even when the yearly totals are close. Be sure to check the dates of the weather data and model versions behind any estimate; proposals often print the model version they used.</li>
			<li><strong>Less shading.</strong> A lower shading percentage, or none, raises the estimate directly.</li>
		</ul>
	</section>

	<section class="sheet-sec sheet-keep">
		<h2>Questions to ask about any production estimate</h2>
		<ul>
			<li>What total system losses does it use, and which losses are included? Is any performance adjustment applied?</li>
			<li>What shading was assumed for each roof face, and how was it measured?</li>
			<li>Which model and weather data produced it, and how current are they?</li>
			<li>Are the system size (kW DC), panel model and inverter model the same as the quote you are comparing it with?</li>
		</ul>
	</section>

	<section class="sheet-sec sheet-sources">
		<h2>Sources</h2>
		<ol>
			<li>National Laboratory of the Rockies, PVWatts Calculator help: System Losses. https://pvwatts.nlr.gov/docs/help_system_sysloss.php</li>
			<li>A. Dobos, PVWatts Version 5 Manual, NREL/TP-6A20-62641, 2014. https://www.osti.gov/biblio/1158421</li>
			<li>NREL, Modeling Photovoltaic Module-Level Power Electronics in the System Advisor Model, NREL/FS-5400-64113, 2015. https://www.nrel.gov/docs/fy15osti/64113.pdf</li>
			<li>C. Deline et al., Availability and Performance Loss Factors for U.S. PV Fleet Systems, NREL/TP-5K00-88769, 2024. https://www.nrel.gov/docs/fy24osti/88769.pdf</li>
			<li>California Energy Commission, CEC-400-2026-006, Appendix C: Photovoltaics. https://www.energy.ca.gov/sites/default/files/2026-09/CEC-400-2026-006-AP-C.pdf</li>
			<li>National Solar Radiation Database (NSRDB) and its annual typical-year updates. https://developer.nlr.gov/docs/solar/nsrdb/ and https://www.osti.gov/biblio/2583469</li>
			<li>System Advisor Model (SAM), National Laboratory of the Rockies. https://github.com/NatLabRockies/SAM</li>
			<li>PV Tech, "US solar asset underperformance worsened over last decade" (kWh Analytics), October 2021. https://www.pv-tech.org/us-solar-asset-underperformance-worsened-over-last-decade-prompting-p50-estimate-concerns</li>
			<li>R. Matsui (kWh Analytics), "Overestimation of solar output," Norton Rose Fulbright Project Finance, October 2020. https://www.projectfinance.law/publications/2020/october/overestimation-of-solar-output</li>
			<li>OpenSolar help center, Energy Production Calculators in OpenSolar. https://support.opensolar.com/hc/en-us/articles/4410730225177</li>
			<li>OpenSolar help center, Stringing Micro Inverters and Power Optimizers. https://support.opensolar.com/hc/en-us/articles/4406931180313</li>
			<li>OpenSolar help center, How to adjust your simulation settings. https://support.opensolar.com/hc/en-us/articles/13155219591183</li>
			<li>U.S. Department of Energy, "Energy Department Renames NREL 'National Lab of the Rockies'," December 1, 2025. https://www.energy.gov/eere/articles/energy-department-renames-nrel-national-lab-rockies</li>
			<li>Solargraf help center, Solargraf production estimates: What you need to know. https://www.solargraf.com/help-center/article/solargraf-production-estimates-what-you-need-to-know</li>
			<li>Aurora Solar help center, System Losses. https://help.aurorasolar.com/hc/en-us/articles/220450107-System-Losses</li>
		</ol>
	</section>
</div>

<footer class="sheet-foot">
	<?= e($company['name'] ?: 'Trifecta Solar') ?><?= $contact ? ' &middot; ' . implode(' &middot; ', array_map('e', $contact)) : '' ?><?= $company['hic'] !== '' ? ' &middot; ' . e($company['hic']) : '' ?><br>
	Prepared <?= e(date('F j, Y')) ?>. Loss settings as used on our proposals that day.
</footer>
