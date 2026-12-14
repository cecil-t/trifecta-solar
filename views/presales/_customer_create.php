<?php
declare(strict_types=1);

use App\Csrf;

/**
 * One-step customer for an opportunity that has none: the name starts as the opportunity's.
 * An existing customer of the same name is used instead of a second record.
 *
 * @var array  $o     opportunity
 * @var string $back  where to return after creating
 */
?>
<form method="post" action="/presales/<?= (int) $o['id'] ?>/customer" class="customer-create">
	<?= Csrf::field() ?>
	<input type="hidden" name="back" value="<?= e($back) ?>">
	<label>Customer name
		<input type="text" name="customer_name" value="<?= e((string) $o['name']) ?>" maxlength="200" required>
	</label>
	<button class="btn btn-primary btn-small">Create customer</button>
	<small class="hint">A sale needs a customer. If one with this name is already in the directory, it is used instead. To pick a different one, use <a href="/presales/<?= (int) $o['id'] ?>/edit">Edit opportunity</a>.</small>
</form>
