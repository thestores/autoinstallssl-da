<?php
/**
 * DirectAdmin administrator: orders of the earlier plugin AutoInstall SSL 2.0 (OldPlugin) and moving them here.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array{title:string,text:string,tone:string}|null $flash
 * @var list<array{user:string,order:string,result:?array{at:int,ok:bool,message:string}}> $rows
 * @var int $waiting    orders not moved yet
 * @var bool $installed 2.0 was on this server when this version was installed in its place
 * @var bool $ready     TheSSLStore API credentials are saved for the current mode
 * @var bool $sandbox   the plugin is in Test mode
 * @var bool $otherMode 2.0 was set to the other mode (live / test)
 * @var int $batch
 */
$form = function (string $do, string $label, string $user = '', string $class = '') use ($e, $guard, $self): string {
    return '<form method="post" action="' . $e($self . '?page=move') . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('move')) . '">'
        . '<input type="hidden" name="do" value="' . $e($do) . '">'
        . ($user !== '' ? '<input type="hidden" name="user" value="' . $e($user) . '">' : '')
        . '<button class="sp-btn' . ($class !== '' ? ' ' . $class : '') . '" type="submit">' . $e($label) . '</button></form>';
};
$users = [];
foreach ($rows as $row) {
    $users[$row['user']][] = $row;
}
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Orders of AutoInstall SSL 2.0</h1>
        <p class="sp-lead">Version 2.0 kept no list of orders. What it leaves is the private key of each order it sent but did not install yet, in the customer's home folder (~/.keys). Moving such an order reads its token with your TheSSLStore API credentials and puts it on that customer's list here; the plugin then finishes it (validation, install) with the same key. Nothing is reissued, and the customer is not asked for anything.</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if (!$ready): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'TheSSLStore API credentials are needed', 'text' => 'Save your Partner Code and API key for ' . ($sandbox ? 'Test' : 'Live') . ' mode in Settings first.', 'action' => '<a class="sp-btn" href="' . $e($self . '?page=settings') . '">Settings</a>']) ?>
<?php endif; ?>
<?php if ($otherMode): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'Version 2.0 used the other mode', 'text' => 'AutoInstall SSL 2.0 was set to ' . ($sandbox ? 'live' : 'test') . ' orders, this version to ' . ($sandbox ? 'test' : 'live') . ' orders. Orders are read in this version\'s mode, so the orders of 2.0 are not found until this version uses the same mode (Settings).']) ?>
<?php endif; ?>

<div class="sp-card">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $rows === [] ? 'Nothing to move' : count($rows) . ' order(s) found, ' . $waiting . ' not moved yet' ?></h2></div>
    <div class="sp-card__body sp-stack">
<?php if ($rows === []): ?>
        <p class="sp-help">No customer has a key of version 2.0 waiting for its certificate. Certificates it has already installed need nothing from you: when the customer adds the order's token on the AutoInstall SSL page, the plugin takes the installed certificate's key and goes on from there.</p>
<?php else: ?>
        <div class="sp-log"><table>
            <thead><tr><th>User</th><th>TheSSLStore order</th><th>State</th><th></th></tr></thead>
            <tbody>
<?php foreach ($users as $user => $orders): ?>
<?php foreach ($orders as $i => $row): $result = $row['result']; ?>
                <tr>
                    <td><?= $i === 0 ? $e($user) : '' ?></td>
                    <td><?= $e($row['order']) ?></td>
                    <td><?= $result === null ? 'Not moved yet' : ($result['ok'] ? 'Moved. ' : 'Not moved: ') . $e($result['message']) ?></td>
                    <td><?php if ($i === 0 && $ready && array_filter($orders, static fn (array $r): bool => empty($r['result']['ok'])) !== []): ?><?= $form('move', 'Move', $user) ?><?php endif; ?></td>
                </tr>
<?php endforeach; ?>
<?php endforeach; ?>
            </tbody>
        </table></div>
<?php if ($ready && $waiting > 0): ?>
        <div class="sp-row"><?= $form('move_all', 'Move all', '', 'sp-btn--primary') ?></div>
        <p class="sp-help">"Move" and "Move all" take up to <?= $e((string)$batch) ?> orders at a time; each takes a few seconds.</p>
<?php endif; ?>
<?php endif; ?>
        <p class="sp-help"><?= $installed ? 'This version was installed in place of AutoInstall SSL 2.0: its pages are gone, its mode setting is kept for this page, and the keys it left stay in the customers\' home folders.' : 'No setting of AutoInstall SSL 2.0 was found when this version was installed (2.0 was not on this server, or it was removed first). Keys it left in the customers\' home folders are still read.' ?></p>
    </div>
</div>
