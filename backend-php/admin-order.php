<?php
// admin-order.php — suivi de production + devis et paiements manuels.
require_once __DIR__ . '/includes/admin.php';
require_once __DIR__ . '/includes/mailer.php';
require_once __DIR__ . '/includes/commercial.php';

$admin = require_admin($pdo);
if (!orders_ready($pdo)) {
    flash_set('error', 'Le suivi des commandes est momentanément indisponible.');
    redirect('/admin.php');
}

$id = (int) ($_GET['id'] ?? 0);
$stmt = $pdo->prepare(
    'SELECT o.*, u.full_name, u.email, u.created_at AS member_since
     FROM orders o JOIN users u ON u.id = o.user_id WHERE o.id = ?'
);
$stmt->execute([$id]);
$order = $stmt->fetch();
if (!$order) {
    flash_set('error', 'Commande introuvable.');
    redirect('/admin.php');
}

$ref = order_ref($order['id']);
$statuses = order_statuses();
$errors = [];
$commercialOk = commercial_ready($pdo);
$quote = $commercialOk ? commercial_quote($pdo, $id) : null;

function admin_money_input($value): ?float {
    $raw = str_replace([" ", "\u{00A0}", ','], ['', '', '.'], trim((string) $value));
    if ($raw === '' || !preg_match('/^\d{1,10}(?:\.\d{1,2})?$/', $raw)) return null;
    $n = (float) $raw;
    return $n > 0 && $n <= 9999999999.99 ? round($n, 2) : null;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        flash_set('error', 'Votre session a expiré. Réessayez.');
        redirect('/admin-order.php?id=' . $id);
    }

    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'save_order_status') {
        $newStatus = (string) ($_POST['status'] ?? '');
        $note = trim((string) ($_POST['note'] ?? ''));
        $notify = !empty($_POST['notify']);
        if (!isset($statuses[$newStatus])) $errors[] = 'Statut invalide.';
        if (mb_strlen($note) > 2000) $errors[] = 'Le message ne doit pas dépasser 2000 caractères.';
        if (!$errors) {
            $changed = $newStatus !== $order['status'];
            if (!$changed && $note === '') {
                flash_set('info', 'Aucun changement à enregistrer.');
                redirect('/admin-order.php?id=' . $id);
            }
            if ($note !== '') {
                $pdo->prepare('UPDATE orders SET status = ?, admin_note = ? WHERE id = ?')->execute([$newStatus, $note, $id]);
            } else {
                $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?')->execute([$newStatus, $id]);
            }
            log_order_event($pdo, $id, $newStatus, $note !== '' ? $note : null);
            $msg = $changed ? 'Statut mis à jour : ' . $statuses[$newStatus]['label'] . '.' : 'Message enregistré.';
            $notifBody = $changed ? 'Nouveau statut : ' . $statuses[$newStatus]['label'] . '.' : 'Nouveau message reçu.';
            if ($note !== '') $notifBody .= ' « ' . mb_substr($note, 0, 200) . ' »';
            notify_user($pdo, (int) $order['user_id'], 'order_status', 'Commande ' . $ref, $notifBody, '/order.php?id=' . $id);
            if ($notify) {
                $sent = send_order_status_email($order['email'], $order['full_name'], (int) $order['id'], $ref,
                    $order['title'], $order['service'], $newStatus, $note);
                flash_set($sent ? 'success' : 'error', $msg . ($sent ? ' Email envoyé.' : " Mais l'email n'a pas pu être envoyé."));
            } else flash_set('success', $msg . ' Aucun email envoyé.');
            redirect('/admin-order.php?id=' . $id);
        }
    } elseif (!$commercialOk) {
        $errors[] = 'Le module commercial est indisponible. Importe d’abord sql/commercial-migration.sql.';
    } elseif ($action === 'save_quote') {
        $amount = admin_money_input($_POST['amount_eur'] ?? '');
        $mode = (string) ($_POST['payment_mode'] ?? 'full');
        $deposit = $mode === 'deposit' ? admin_money_input($_POST['deposit_amount_eur'] ?? '') : null;
        $daysRaw = trim((string) ($_POST['delivery_days'] ?? ''));
        $days = $daysRaw === '' ? null : (filter_var($daysRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]) !== false ? (int) $daysRaw : -1);
        $conditions = trim((string) ($_POST['conditions'] ?? ''));
        $expiry = trim((string) ($_POST['expires_at'] ?? ''));
        if ($amount === null) $errors[] = 'Indique un montant total valide en euros.';
        if (!in_array($mode, ['full', 'deposit'], true)) $errors[] = 'Mode de paiement invalide.';
        if ($mode === 'deposit' && ($deposit === null || $amount !== null && $deposit >= $amount)) $errors[] = 'L’acompte doit être positif et inférieur au montant total.';
        if ($days === -1) $errors[] = 'Le délai doit être compris entre 1 et 3650 jours.';
        if (mb_strlen($conditions) > 5000) $errors[] = 'Les conditions ne doivent pas dépasser 5000 caractères.';
        if ($expiry !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiry) || !strtotime($expiry))) $errors[] = 'La date de validité est invalide.';
        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $lockStmt = $pdo->prepare('SELECT * FROM order_quotes WHERE order_id=? FOR UPDATE');
                $lockStmt->execute([$id]);
                $locked = $lockStmt->fetch() ?: null;
                if ($locked && $locked['status'] === 'accepted') throw new RuntimeException('Un devis accepté ne peut plus être modifié. Crée une nouvelle commande si le besoin change.');
                $version = $locked ? (int) $locked['version'] + 1 : 1;
                if ($locked) {
                    $pdo->prepare(
                        "UPDATE order_quotes SET version=?, amount_eur=?, delivery_days=?, conditions=?, payment_mode=?,
                         deposit_amount_eur=?, status='draft', expires_at=?, sent_at=NULL, responded_at=NULL,
                         accepted_version=NULL, response_note=NULL WHERE id=?"
                    )->execute([$version, $amount, $days, $conditions !== '' ? $conditions : null, $mode, $deposit, $expiry !== '' ? $expiry : null, $locked['id']]);
                    $quoteId = (int) $locked['id'];
                } else {
                    $pdo->prepare(
                        "INSERT INTO order_quotes (order_id, version, amount_eur, delivery_days, conditions, payment_mode,
                         deposit_amount_eur, status, expires_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, 'draft', ?, ?)"
                    )->execute([$id, $version, $amount, $days, $conditions !== '' ? $conditions : null, $mode, $deposit, $expiry !== '' ? $expiry : null, (int) $admin['id']]);
                    $quoteId = (int) $pdo->lastInsertId();
                }
                $fresh = commercial_quote($pdo, $id);
                commercial_snapshot($pdo, $fresh, (int) $admin['id']);
                $pdo->commit();
                flash_set('success', 'Devis enregistré en brouillon (version ' . $version . '). Tu peux le vérifier avant de l’envoyer.');
                redirect('/admin-order.php?id=' . $id);
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Impossible d’enregistrer le devis.';
                error_log('Softener Lab quote save: ' . $e->getMessage());
            }
        }
    } elseif ($action === 'send_quote') {
        $quote = commercial_quote($pdo, $id);
        if (!$quote || $quote['status'] !== 'draft') $errors[] = 'Seul un devis en brouillon peut être envoyé.';
        else {
            $pdo->prepare("UPDATE order_quotes SET status='sent', sent_at=NOW(), responded_at=NULL WHERE id=? AND status='draft'")->execute([$quote['id']]);
            commercial_notify_member($pdo, $order, 'Votre devis est disponible', 'Le devis ' . $ref . ' est prêt. Consultez-le dans votre espace membre.');
            $body = '<p>Bonjour ' . mail_h($order['full_name']) . ',</p><p>Votre devis pour <strong>' . mail_h($order['title']) . '</strong> est disponible dans votre espace Softener Lab.</p><p>Montant : <strong>' . commercial_eur($quote['amount_eur']) . '</strong>.</p>';
            $url = SITE_URL . '/order.php?id=' . $id;
            $sent = send_html_email($order['email'], $order['full_name'], '[Softener Lab] Votre devis ' . $ref,
                email_layout('Votre devis est disponible', $body, ['Consulter mon devis', $url]),
                "Bonjour {$order['full_name']}, votre devis {$ref} est disponible : {$url}");
            flash_set($sent ? 'success' : 'error', $sent ? 'Devis envoyé au membre par notification et email.' : 'Devis publié dans son espace, mais l’email n’a pas pu être envoyé.');
            redirect('/admin-order.php?id=' . $id);
        }
    } elseif ($action === 'add_payment') {
        $quote = commercial_quote($pdo, $id);
        $type = (string) ($_POST['payment_type'] ?? '');
        $amount = admin_money_input($_POST['payment_amount'] ?? '');
        $url = trim((string) ($_POST['payment_url'] ?? ''));
        $note = trim((string) ($_POST['payment_note'] ?? ''));
        if (!$quote || $quote['status'] !== 'accepted' || (int) $quote['accepted_version'] !== (int) $quote['version']) $errors[] = 'Le devis doit être accepté avant de créer un lien de paiement.';
        if (!in_array($type, ['full', 'deposit', 'balance'], true)) $errors[] = 'Type de paiement invalide.';
        if ($amount === null) $errors[] = 'Montant du paiement invalide.';
        if (!commercial_valid_payment_url($url)) $errors[] = 'Le lien doit être une URL HTTPS valide.';
        if (mb_strlen($note) > 1000) $errors[] = 'La note ne doit pas dépasser 1000 caractères.';
        if ($quote && $amount !== null) {
            $paid = commercial_paid_total($pdo, $id);
            $reserved = commercial_reserved_total($pdo, $id);
            $remaining = round((float) $quote['amount_eur'] - $reserved, 2);
            if ($amount > $remaining + 0.001) $errors[] = 'Ce montant dépasse le solde encore disponible (' . commercial_eur(max(0, $remaining)) . ').';
            if ($quote['payment_mode'] === 'full' && ($type !== 'full' || abs($amount - (float) $quote['amount_eur']) > 0.001)) $errors[] = 'Ce devis prévoit un paiement intégral en une fois.';
            if ($quote['payment_mode'] === 'deposit') {
                if ($type === 'deposit' && ($reserved > 0 || $paid > 0 || abs($amount - (float) $quote['deposit_amount_eur']) > 0.001)) $errors[] = 'Un seul lien d’acompte peut être actif ; il doit correspondre exactement au montant prévu.';
                elseif ($type === 'balance' && $paid + 0.001 < (float) $quote['deposit_amount_eur']) $errors[] = 'Le solde ne peut être proposé qu’après confirmation de l’acompte.';
                elseif ($type === 'full') $errors[] = 'Ce devis prévoit un acompte puis le règlement du solde.';
            }
        }
        if (!$errors) {
            try {
                $pdo->beginTransaction();
                $lockStmt = $pdo->prepare('SELECT * FROM order_quotes WHERE id=? AND order_id=? FOR UPDATE');
                $lockStmt->execute([$quote['id'], $id]);
                $lockedQuote = $lockStmt->fetch();
                if (!$lockedQuote || $lockedQuote['status'] !== 'accepted'
                    || (int) $lockedQuote['accepted_version'] !== (int) $lockedQuote['version']) {
                    throw new RuntimeException('Le devis n’est plus dans un état permettant un paiement.');
                }
                $reservedNow = commercial_reserved_total($pdo, $id);
                $paidNow = commercial_paid_total($pdo, $id);
                $remainingNow = round((float) $lockedQuote['amount_eur'] - $reservedNow, 2);
                if ($amount > $remainingNow + 0.001) throw new RuntimeException('Le montant dépasse le solde disponible : ' . commercial_eur(max(0, $remainingNow)) . '.');
                if ($lockedQuote['payment_mode'] === 'deposit') {
                    if ($type === 'deposit' && ($reservedNow > 0.001 || $paidNow > 0.001
                        || abs($amount - (float) $lockedQuote['deposit_amount_eur']) > 0.001)) {
                        throw new RuntimeException('Un seul lien d’acompte actif est autorisé et son montant doit correspondre à l’acompte prévu.');
                    }
                    if ($type === 'balance' && $paidNow + 0.001 < (float) $lockedQuote['deposit_amount_eur']) {
                        throw new RuntimeException('Le solde ne peut être proposé qu’après confirmation de l’acompte.');
                    }
                }
                $pdo->prepare(
                    "INSERT INTO order_payments (order_id, quote_id, payment_type, amount_eur, payment_url, status, note, created_by)
                     VALUES (?, ?, ?, ?, ?, 'pending', ?, ?)"
                )->execute([$id, $lockedQuote['id'], $type, $amount, $url, $note !== '' ? $note : null, (int) $admin['id']]);
                $pdo->commit();
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'Impossible de créer le lien de paiement.';
                if (!($e instanceof RuntimeException)) error_log('Softener Lab payment link: ' . $e->getMessage());
            }
        }
        if (!$errors) {
            commercial_notify_member($pdo, $order, 'Lien de paiement disponible', commercial_payment_type_label($type) . ' : ' . commercial_eur($amount) . '. Vous pouvez régler en ligne depuis votre commande.');
            $body = '<p>Bonjour ' . mail_h($order['full_name']) . ',</p><p>Un lien de paiement est disponible pour votre commande <strong>' . mail_h($ref) . '</strong>.</p><p>' . mail_h(commercial_payment_type_label($type)) . ' : <strong>' . commercial_eur($amount) . '</strong>.</p>';
            $urlOrder = SITE_URL . '/order.php?id=' . $id;
            $sent = send_html_email($order['email'], $order['full_name'], '[Softener Lab] Lien de paiement disponible',
                email_layout('Paiement disponible', $body, ['Voir ma commande', $urlOrder]),
                "Un lien de paiement de " . commercial_eur($amount) . " est disponible : {$urlOrder}");
            flash_set($sent ? 'success' : 'error', $sent ? 'Lien de paiement ajouté et membre notifié.' : 'Lien ajouté, mais l’email n’a pas pu être envoyé.');
            redirect('/admin-order.php?id=' . $id);
        }
    } elseif (in_array($action, ['mark_received', 'cancel_payment'], true)) {
        $paymentId = (int) ($_POST['payment_id'] ?? 0);
        $paymentStmt = $pdo->prepare('SELECT * FROM order_payments WHERE id=? AND order_id=?');
        $paymentStmt->execute([$paymentId, $id]);
        $payment = $paymentStmt->fetch();
        if (!$payment || $payment['status'] !== 'pending') $errors[] = 'Ce paiement n’est plus en attente.';
        else {
            if ($action === 'mark_received') {
                $pdo->prepare("UPDATE order_payments SET status='received', received_at=NOW() WHERE id=?")->execute([$paymentId]);
                $message = commercial_payment_type_label($payment['payment_type']) . ' confirmé : ' . commercial_eur($payment['amount_eur']) . '.';
                commercial_notify_member($pdo, $order, 'Paiement confirmé', $message);
                $body = '<p>Bonjour ' . mail_h($order['full_name']) . ',</p><p>Nous confirmons la réception de votre règlement de <strong>' . commercial_eur($payment['amount_eur']) . '</strong> (' . mail_h(commercial_payment_type_label($payment['payment_type'])) . ').</p>';
                $memberUrl = SITE_URL . '/order.php?id=' . $id;
                send_html_email($order['email'], $order['full_name'], '[Softener Lab] Paiement confirmé',
                    email_layout('Paiement confirmé', $body, ['Voir ma commande', $memberUrl]),
                    'Votre paiement de ' . commercial_eur($payment['amount_eur']) . ' a été confirmé. ' . $memberUrl);
                flash_set('success', 'Paiement marqué comme reçu. Le solde a été recalculé et le membre a été averti.');
            } else {
                $pdo->prepare("UPDATE order_payments SET status='cancelled' WHERE id=?")->execute([$paymentId]);
                commercial_notify_member($pdo, $order, 'Lien de paiement annulé', 'Le lien de paiement de ' . commercial_eur($payment['amount_eur']) . ' a été annulé. Softener Lab vous communiquera un nouveau lien si nécessaire.');
                flash_set('success', 'Lien de paiement annulé et membre averti.');
            }
            redirect('/admin-order.php?id=' . $id);
        }
    } else {
        $errors[] = 'Action inconnue.';
    }
}

$quote = $commercialOk ? commercial_quote($pdo, $id) : null;
$payments = $commercialOk ? commercial_payments($pdo, $id) : [];
$hasPendingPayment = count(array_filter($payments, static fn($p) => $p['status'] === 'pending')) > 0;
$quoteVersions = [];
if ($commercialOk && $quote) {
    $versionStmt = $pdo->prepare('SELECT version, amount_eur, payment_mode, deposit_amount_eur, created_at FROM order_quote_versions WHERE quote_id=? ORDER BY version DESC');
    $versionStmt->execute([$quote['id']]);
    $quoteVersions = $versionStmt->fetchAll();
}
$paidTotal = $commercialOk ? commercial_paid_total($pdo, $id) : 0.0;
$remaining = $quote ? max(0, round((float) $quote['amount_eur'] - $paidTotal, 2)) : 0.0;
$statuses = order_statuses();

admin_page_start($ref, $order['title'], 'Commande ' . $ref . ' · ' . $order['full_name'], 'orders');
?>
    <p class="back-link"><a href="/admin.php">← Toutes les commandes</a></p>
    <?php foreach ($errors as $err): ?><div class="alert alert--error" role="alert"><?= e($err) ?></div><?php endforeach; ?>

    <div class="order-detail">
      <div>
        <div class="content-card">
          <h3>Besoin du membre</h3>
          <p class="order-brief"><?= nl2br(e($order['brief'])) ?></p>
        </div>
        <?php if (!empty($order['admin_note'])): ?>
          <div class="admin-note"><strong>Dernier message envoyé au membre</strong><p><?= nl2br(e($order['admin_note'])) ?></p></div>
        <?php endif; ?>

        <form class="form-box member-box" method="post" action="/admin-order.php?id=<?= (int) $id ?>" style="margin-top:24px;">
          <h2 class="member-h2 member-h2--box">Suivi de production</h2>
          <?= csrf_field() ?><input type="hidden" name="action" value="save_order_status">
          <div class="form-row"><label for="status">Statut de production</label>
            <select id="status" name="status"><?php foreach ($statuses as $key => $s): ?>
              <option value="<?= e($key) ?>"<?= $key === $order['status'] ? ' selected' : '' ?>><?= e($s['label']) ?></option>
            <?php endforeach; ?></select>
          </div>
          <div class="form-row"><label for="note">Message au membre <span class="form-hint-inline">(facultatif)</span></label>
            <textarea id="note" name="note" maxlength="2000" placeholder="Ex : Première maquette prête, nous vous envoyons les fichiers demain."></textarea></div>
          <label class="check-row check-row--ok"><input type="checkbox" name="notify" value="1" checked><span>Prévenir le membre par email (<?= e($order['email']) ?>)</span></label>
          <button type="submit" class="btn-primary">Enregistrer le suivi</button>
        </form>

        <section class="commercial-panel">
          <div class="commercial-panel__head"><div><span class="eyebrow-line"><span class="dot"></span> COMMERCIAL</span><h2 class="member-h2">Devis</h2></div>
            <?php if ($quote): ?><span class="badge badge--info"><?= e(commercial_quote_label($quote['status'])) ?> · v<?= (int) $quote['version'] ?></span><?php endif; ?>
          </div>
          <?php if (!$commercialOk): ?>
            <div class="alert alert--error">Les tables commerciales ne sont pas installées. Importe le fichier <code>sql/commercial-migration.sql</code> dans phpMyAdmin.</div>
          <?php else: ?>
            <?php if ($quote && $quote['status'] === 'accepted'): ?>
              <div class="alert alert--info">Le devis version <?= (int) $quote['accepted_version'] ?> a été accepté. Il est verrouillé pour préserver l’accord du client.</div>
              <div class="commercial-summary">
                <div><span>Montant du devis</span><strong><?= e(commercial_eur($quote['amount_eur'])) ?></strong></div>
                <div><span>Déjà reçu</span><strong><?= e(commercial_eur($paidTotal)) ?></strong></div>
                <div><span>Reste à recevoir</span><strong><?= e(commercial_eur($remaining)) ?></strong></div>
                <div><span>État du règlement</span><strong><?= e(commercial_payment_progress($quote, $paidTotal, $payments)) ?></strong></div>
              </div>
            <?php else: ?>
              <form class="form-box member-box commercial-form" method="post" action="/admin-order.php?id=<?= (int) $id ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="save_quote">
                <h3><?= $quote ? 'Modifier le brouillon / préparer une nouvelle version' : 'Préparer un devis' ?></h3>
                <div class="form-row"><label for="amount_eur">Montant total (EUR)</label><input id="amount_eur" name="amount_eur" type="number" min="0.01" step="0.01" required value="<?= $quote ? e($quote['amount_eur']) : '' ?>" placeholder="Ex. 850.00"></div>
                <div class="form-row"><label for="delivery_days">Délai estimé (jours, facultatif)</label><input id="delivery_days" name="delivery_days" type="number" min="1" max="3650" value="<?= $quote && $quote['delivery_days'] ? (int) $quote['delivery_days'] : '' ?>"></div>
                <div class="form-row"><label for="payment_mode">Modalité de paiement</label><select id="payment_mode" name="payment_mode"><option value="full"<?= !$quote || $quote['payment_mode']==='full' ? ' selected' : '' ?>>Paiement intégral</option><option value="deposit"<?= $quote && $quote['payment_mode']==='deposit' ? ' selected' : '' ?>>Acompte puis solde</option></select></div>
                <div class="form-row"><label for="deposit_amount_eur">Montant de l’acompte (EUR)</label><input id="deposit_amount_eur" name="deposit_amount_eur" type="number" min="0.01" step="0.01" value="<?= $quote && $quote['deposit_amount_eur'] ? e($quote['deposit_amount_eur']) : '' ?>" placeholder="Ex. 300.00"><small class="form-hint">À renseigner si le devis prévoit un acompte.</small></div>
                <div class="form-row"><label for="expires_at">Valable jusqu’au (facultatif)</label><input id="expires_at" name="expires_at" type="date" value="<?= $quote && $quote['expires_at'] ? e($quote['expires_at']) : '' ?>"></div>
                <div class="form-row"><label for="conditions">Détails, livrables et conditions</label><textarea id="conditions" name="conditions" maxlength="5000" rows="6" placeholder="Décris les livrables, le périmètre, les révisions incluses et les conditions."><?= $quote ? e($quote['conditions']) : '' ?></textarea></div>
                <button type="submit" class="btn-primary">Enregistrer le devis</button>
              </form>
              <?php if ($quote && $quote['status'] === 'draft'): ?>
                <form method="post" action="/admin-order.php?id=<?= (int) $id ?>" class="commercial-inline-form">
                  <?= csrf_field() ?><input type="hidden" name="action" value="send_quote">
                  <button type="submit" class="btn-primary">Envoyer ce devis au membre</button>
                </form>
              <?php endif; ?>
            <?php endif; ?>

            <?php if ($quote && $quote['status'] !== 'accepted'): ?>
              <div class="commercial-summary"><div><span>Montant du devis</span><strong><?= e(commercial_eur($quote['amount_eur'])) ?></strong></div><div><span>Version</span><strong>v<?= (int) $quote['version'] ?></strong></div><div><span>État</span><strong><?= e(commercial_quote_label($quote['status'])) ?></strong></div></div>
            <?php endif; ?>

            <?php if ($quote && $quote['status'] === 'accepted' && $remaining > 0.001 && !$hasPendingPayment): ?>
              <?php $firstDepositPaid = commercial_paid_total($pdo, $id) + 0.001 >= (float) $quote['deposit_amount_eur']; ?>
              <form class="form-box member-box commercial-form" method="post" action="/admin-order.php?id=<?= (int) $id ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="add_payment">
                <h3>Ajouter un lien de paiement</h3>
                <div class="form-row"><label for="payment_type">Type de règlement</label><select id="payment_type" name="payment_type" required>
                  <?php if ($quote['payment_mode'] === 'full'): ?><option value="full">Paiement intégral</option>
                  <?php else: ?>
                    <?php if (!$firstDepositPaid && $paidTotal < 0.001): ?><option value="deposit">Acompte prévu (<?= e(commercial_eur($quote['deposit_amount_eur'])) ?>)</option>
                    <?php else: ?><option value="balance">Solde restant</option><?php endif; ?>
                  <?php endif; ?>
                </select></div>
                <div class="form-row"><label for="payment_amount">Montant à régler (EUR)</label><input id="payment_amount" name="payment_amount" type="number" min="0.01" max="<?= e(number_format($remaining, 2, '.', '')) ?>" step="0.01" required value="<?= e(number_format($quote['payment_mode']==='full' ? $remaining : (!$firstDepositPaid && $paidTotal < 0.001 ? (float)$quote['deposit_amount_eur'] : $remaining), 2, '.', '')) ?>"></div>
                <div class="form-row"><label for="payment_url">Lien de paiement sécurisé (HTTPS)</label><input id="payment_url" name="payment_url" type="url" maxlength="2000" required placeholder="https://…"></div>
                <div class="form-row"><label for="payment_note">Note (facultatif)</label><input id="payment_note" name="payment_note" type="text" maxlength="1000" placeholder="Ex. Acompte de démarrage"></div>
                <button type="submit" class="btn-primary">Ajouter le lien et prévenir le membre</button>
              </form>
            <?php endif; ?>

            <?php if ($quote && $quote['status'] === 'accepted' && $remaining > 0.001 && $hasPendingPayment): ?>
              <div class="alert alert--info">Un lien de paiement est déjà en attente. Confirme sa réception ou annule-le avant d’en créer un autre.</div>
            <?php endif; ?>

            <?php if ($quoteVersions): ?>
              <details class="commercial-version-history"><summary>Historique des versions du devis (<?= count($quoteVersions) ?>)</summary>
                <?php foreach ($quoteVersions as $versionRow): ?>
                  <div><strong>Version <?= (int) $versionRow['version'] ?></strong><span><?= e(commercial_eur($versionRow['amount_eur'])) ?> · <?= e($versionRow['payment_mode'] === 'deposit' ? 'Acompte puis solde' : 'Paiement intégral') ?> · <?= e(fr_date($versionRow['created_at'])) ?></span></div>
                <?php endforeach; ?>
              </details>
            <?php endif; ?>

            <?php if ($quote && $payments): ?>
              <div class="commercial-payments"><h3>Historique des règlements</h3>
                <?php foreach ($payments as $payment): ?>
                  <div class="commercial-payment">
                    <div><strong><?= e(commercial_payment_type_label($payment['payment_type'])) ?></strong><span><?= e(commercial_eur($payment['amount_eur'])) ?> · <?= e(commercial_payment_label($payment['status'])) ?></span><?php if ($payment['note']): ?><small><?= e($payment['note']) ?></small><?php endif; ?></div>
                    <div class="commercial-payment__actions">
                      <a class="btn-outline btn-small" href="<?= e($payment['payment_url']) ?>" target="_blank" rel="noopener noreferrer">Ouvrir le lien</a>
                      <?php if ($payment['status'] === 'pending'): ?>
                        <form method="post" action="/admin-order.php?id=<?= (int) $id ?>"><?= csrf_field() ?><input type="hidden" name="action" value="mark_received"><input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>"><button class="btn-primary btn-small" type="submit">Marquer reçu</button></form>
                        <form method="post" action="/admin-order.php?id=<?= (int) $id ?>"><?= csrf_field() ?><input type="hidden" name="action" value="cancel_payment"><input type="hidden" name="payment_id" value="<?= (int) $payment['id'] ?>"><button class="btn-outline btn-small" type="submit">Annuler</button></form>
                      <?php endif; ?>
                    </div>
                  </div>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          <?php endif; ?>
        </section>

        <?php $events = get_order_events($pdo, $id); if ($events): ?>
          <div class="content-card" style="margin-top:24px;"><h3>Historique de production</h3><ul class="order-history">
            <?php foreach (array_reverse($events) as $ev): ?><li><span class="order-history__status"><?= e($statuses[$ev['status']]['label'] ?? $ev['status']) ?></span><span class="order-history__date"><?= e(fr_date($ev['created_at'])) ?> à <?= e(date('H:i', strtotime($ev['created_at']))) ?></span><?php if ($ev['note']): ?><p class="order-history__note"><?= nl2br(e($ev['note'])) ?></p><?php endif; ?></li><?php endforeach; ?>
          </ul></div>
        <?php endif; ?>
      </div>

      <aside class="content-card"><h3>Détails</h3><dl class="order-facts">
        <dt>Statut production</dt><dd><?= order_badge($order['status']) ?></dd>
        <dt>Membre</dt><dd><?= e($order['full_name']) ?></dd><dt>Email</dt><dd><a href="mailto:<?= e($order['email']) ?>"><?= e($order['email']) ?></a></dd>
        <dt>Service</dt><dd><?= e(order_category_label($order['category'])) ?> · <?= e($order['service']) ?></dd>
        <dt>Reçue le</dt><dd><?= e(fr_date($order['created_at'])) ?></dd>
        <?php if ($order['deadline']): ?><dt>Échéance souhaitée</dt><dd><?= e(fr_date($order['deadline'])) ?></dd><?php endif; ?>
        <dt>Membre depuis</dt><dd><?= e(fr_date($order['member_since'])) ?></dd>
      </dl></aside>
    </div>
<?php member_page_end(); ?>
