<?php declare(strict_types=1); ?>
<?php foreach ($expiring as $machine): ?>
    <?php $days = intdiv($machine['expires_at'] - time(), 86400) ?>
    <p class="alert"><?= match (true) {
        $machine['state'] === 'expired' => t('The key of %s has run out. Its agents cannot sign in.', $this->text->e($machine['name'])),
        $days < 1 => t('The key of %s runs out today.', $this->text->e($machine['name'])),
        $days === 1 => t('The key of %s runs out in 1 day.', $this->text->e($machine['name'])),
        default => t('The key of %s runs out in %d days.', $this->text->e($machine['name']), $days),
    } ?>
    <?= $this->url->link(t('Renew it in Machines'), 'MachineController', 'index', ['plugin' => 'McpServer'], false, '', '', false, 'machine-' . $machine['id']) ?></p>
<?php endforeach ?>
