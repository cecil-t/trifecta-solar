<?php
use App\Auth;
use App\Csrf;

$user = Auth::user();
$path = current_path();
$nav = [
	['/', 'Dashboard', true],
	...(App\Presales::canUse() ? [['/presales', 'Sales', true]] : []),
	['/projects', 'Projects', true],
	['/service', 'Service', true],
	['/tasks', 'Tasks', true],
	['/reports', 'Reports', true],
	['/monitor', 'Monitor', true],
];
$isActive = static fn (string $href) => $href === '/' ? $path === '/' : (str_starts_with($path, $href)
	|| ($href === '/presales' && str_starts_with($path, '/commissions'))); // commissions belong to Sales
?>
<!doctype html>
<html lang="en">
<head>
	<?= App\View::partial('partials/head', ['title' => $title ?? null, 'refresh' => $refresh ?? null]) ?>
</head>
<body>
<header class="topbar">
	<div class="topbar-inner">
		<a href="/" class="brand" aria-label="Trifecta Solar home">
			<img src="<?= asset('assets/img/logo-horizontal.png') ?>" alt="Trifecta Solar" width="143" height="42">
		</a>

		<nav class="mainnav" aria-label="Main">
			<?php foreach ($nav as [$href, $label, $ready]): ?>
				<?php if ($ready): ?>
					<a href="<?= $href ?>" class="<?= $isActive($href) ? 'active' : '' ?>"><?= e($label) ?></a>
				<?php else: ?>
					<span class="soon" title="Coming soon"><?= e($label) ?></span>
				<?php endif; ?>
			<?php endforeach; ?>
		</nav>

		<form class="topsearch" method="get" action="/search" role="search">
			<input type="search" name="q" value="<?= e($path === '/search' ? trim((string) ($_GET['q'] ?? '')) : '') ?>" placeholder="Search" aria-label="<?= App\Presales::canUse() ? 'Search projects, service and Sales' : 'Search projects and service' ?>" enterkeyhint="search">
		</form>

		<details class="navmenu">
			<summary class="<?= $isActive('/customers') || $isActive('/organizations') || $isActive('/municipalities') || $isActive('/directory') || $isActive('/admin') || $isActive('/users') ? 'active' : '' ?>">Lists &#9662;</summary>
			<div class="usermenu-panel">
				<a href="/customers">Customers</a>
				<a href="/municipalities">Municipalities</a>
				<a href="/directory">Directory (third parties)</a>
				<a href="/presales/catalog">Sales catalog</a>
				<a href="/presales/rates">Sales rates</a>
				<a href="/presales/terms">Proposal terms</a>
				<?php if (App\Commissions::canUse()): ?><a href="/commissions">Sales commissions</a><?php endif; ?>
				<?php if (Auth::isAdmin()): ?>
					<a href="/admin/template" class="menu-admin">Task template <span class="menu-tag">Admin</span></a>
					<a href="/users" class="menu-admin">Users <span class="menu-tag">Admin</span></a>
				<?php endif; ?>
			</div>
		</details>

		<details class="usermenu">
			<summary>
				<?php $updateCount = Auth::isAdmin() ? App\Updates::count() : 0; ?>
				<span class="avatar<?= $updateCount ? ' has-dot' : '' ?>"><?= e($user['initials'] ?: mb_substr($user['name'], 0, 1)) ?><?php if ($updateCount): ?><span class="alert-dot" title="<?= $updateCount ?> update<?= $updateCount === 1 ? '' : 's' ?> available: see About"></span><?php endif; ?></span>
				<span class="usermenu-name"><?= e($user['name']) ?></span>
			</summary>
			<div class="usermenu-panel">
				<a href="/account">My account</a>
				<a href="/help">Help</a>
				<a href="/about<?= $updateCount ? '#updates' : '' ?>">About<?php if ($updateCount): ?> <span class="alert-dot dot-inline" title="Updates available"></span><span class="visually-hidden"> (updates available)</span><?php endif; ?></a>
				<form method="post" action="/logout">
					<?= Csrf::field() ?>
					<button type="submit" class="linklike">Sign out</button>
				</form>
			</div>
		</details>
	</div>
</header>

<main class="page<?= !empty($wide) ? ' page-wide' : '' ?>">
	<?= App\View::partial('partials/flashes') ?>
	<?= $content ?>
</main>

<?php if (($helpTopic = App\Help::$current) !== null): ?>
<aside class="help-panel" id="help-panel" aria-labelledby="help-panel-title">
	<div class="help-panel-head">
		<div>
			<div class="page-kicker">Help</div>
			<h2 id="help-panel-title"><?= e(App\Help::title($helpTopic)) ?></h2>
		</div>
		<button type="button" class="help-close" data-help-close title="Close help (Esc)"><span aria-hidden="true">&times;</span><span class="visually-hidden">Close help</span></button>
	</div>
	<div class="help-text help-panel-body"><?= App\Help::html($helpTopic) ?></div>
	<p class="help-panel-foot"><a href="/help">All help topics</a></p>
</aside>
<?php endif; ?>

<footer class="footer">
	<a href="/about">Trifecta Solar Ops Tracker</a>
</footer>
<script src="<?= asset('assets/js/app.js') ?>"></script>
</body>
</html>
