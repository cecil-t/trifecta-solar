<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Db;
use App\Presales;
use App\Service;
use App\Tasks;
use App\View;

/**
 * The search box in the top bar: projects, service tickets and Sales opportunities in one list,
 * matched on the same fields as the Projects, Service and Sales list searches (opportunities only
 * for people who use Sales, and only the ones they can see there). A single match opens it directly.
 */
final class SearchController
{
	public function index(): void
	{
		$q = trim((string) ($_GET['q'] ?? ''));
		$projects = $tickets = $opps = [];
		if ($q !== '') {
			$like = '%' . $q . '%';
			[$projAddr, $projAddrParams] = \App\Address::searchLike(['p.site_street', 'p.site_city', 'p.site_zip'], $q);
			[$ticketAddr, $ticketAddrParams] = \App\Address::searchLike(['t.site_street', 't.site_city', 't.site_zip'], $q);
			$projects = Db::all(
				'SELECT p.*, u.initials AS sales_initials, u.name AS sales_name, m.name AS municipality_name, c.name AS customer_name
				 FROM projects p
				 LEFT JOIN users u ON u.id = p.salesperson_id
				 LEFT JOIN municipalities m ON m.id = p.municipality_id
				 LEFT JOIN organizations c ON c.id = p.customer_id
				 WHERE p.name LIKE ? OR p.project_number LIKE ? OR c.name LIKE ? OR m.name LIKE ? OR ' . $projAddr . '
				 ORDER BY p.project_number DESC',
				[...array_fill(0, 4, $like), ...$projAddrParams]
			);
			$tasks = Tasks::forProjects(array_column($projects, 'id'));
			foreach ($projects as &$p) {
				$p['status'] = Tasks::status($p, $tasks[(int) $p['id']] ?? []);
			}
			unset($p);

			$tickets = Db::all(
				'SELECT t.*, c.name AS customer_name, p.project_number, ' . Service::visitColumns() . '
				 FROM service_tickets t
				 LEFT JOIN organizations c ON c.id = t.customer_id
				 LEFT JOIN projects p ON p.id = t.project_id
				 WHERE t.ticket_number LIKE ? OR c.name LIKE ? OR t.description LIKE ? OR ' . $ticketAddr . '
				 ORDER BY t.ticket_number DESC',
				[...array_fill(0, 3, $like), ...$ticketAddrParams]
			);
			foreach ($tickets as &$t) {
				$t['status'] = Service::status($t);
			}
			unset($t);

			if (Presales::canUse()) {
				[$vis, $visParams] = Presales::visibleWhere();
				[$oppAddr, $oppAddrParams] = \App\Address::searchLike(['o.site_street', 'o.site_city', 'o.site_zip'], $q);
				$opps = Db::all(
					'SELECT o.*, c.name AS customer_name, u.initials AS sales_initials, u.name AS sales_name, p.project_number,
						(SELECT COUNT(*) FROM presales_designs d WHERE d.opportunity_id = o.id) AS design_count
					 FROM presales_opportunities o
					 LEFT JOIN organizations c ON c.id = o.customer_id
					 LEFT JOIN users u ON u.id = o.salesperson_id
					 LEFT JOIN projects p ON p.id = o.project_id
					 WHERE ' . $vis . ' AND (o.name LIKE ? OR c.name LIKE ? OR ' . $oppAddr . ')
					 ORDER BY o.updated_at DESC',
					[...$visParams, $like, $like, ...$oppAddrParams]
				);
			}

			if (count($projects) + count($tickets) + count($opps) === 1) {
				// No results page to go back to, so the back link goes to the plain list instead of an older search.
				if ($opps) {
					redirect('/presales/' . (int) $opps[0]['id']);
				}
				$_SESSION[$projects ? 'projects_list' : 'service_list'] = $projects ? '/projects' : '/service';
				redirect($projects ? '/projects/' . (int) $projects[0]['id'] : '/service/' . (int) $tickets[0]['id']);
			}
			// The back link on a project or ticket returns to these results.
			$here = '/search?' . http_build_query(['q' => $q]);
			$_SESSION['projects_list'] = $here;
			$_SESSION['service_list'] = $here;
		}

		View::render('search', ['title' => $q !== '' ? 'Search: ' . $q : 'Search', 'q' => $q, 'projects' => $projects, 'tickets' => $tickets, 'opps' => $opps,
			'withSales' => Presales::canUse()]);
	}
}
