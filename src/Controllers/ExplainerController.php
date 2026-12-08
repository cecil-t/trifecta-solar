<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Presales;
use App\Production;
use App\View;

/**
 * Production explainer: a printable handout for salespeople and customers on how the tracker
 * estimates solar production, what the published defaults are, what measured systems show, and
 * why another quote for the same size system can show more. The wording is generic; the
 * company's own loss settings and contact details are read from Sales rates.
 */
final class ExplainerController
{
	public function production(): void
	{
		if (!Presales::canEdit()) {
			View::render('errors/403', ['title' => 'Not allowed'], 'layout', 403);
			return;
		}
		View::render('presales/explainer', [
			'title' => 'How we estimate solar production',
			'model' => isset(Production::MODELS[Presales::setting('production_model')]) ? Presales::setting('production_model') : 'detailed',
			'other' => Presales::num('production_other_loss'),
			'optimizer' => Presales::num('production_optimizer_loss'),
			'samAdjust' => Presales::num('production_sam_adjust'),
			'degradation' => Presales::num('degradation_default'),
			'company' => [
				'name' => Presales::setting('company_legal_name'),
				'address' => Presales::setting('company_address'),
				'phone' => Presales::setting('company_phone'),
				'email' => Presales::setting('company_email'),
				'website' => Presales::setting('company_website'),
				'hic' => Presales::setting('company_hic'),
			],
			'back' => local_path((string) ($_GET['back'] ?? ''), '/presales/rates#production'),
		], 'print_layout');
	}
}
