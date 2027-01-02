<?php
// order.php — détail de commande, décision sur le devis et accès aux paiements.
require_once __DIR__ . '/includes/commercial.php';
require_once __DIR__ . '/includes/mailer.php';

$user = require_member($pdo);
$uid = (int) $user['id'];
if (!orders_ready($pdo)) {
    flash_set('error', 'Le suivi des commandes est momentanément indisponible.');
    redirect('/orders.php');
}

$id = (int) ($_GET['id'] ?? $_POST['id'] ?? 0);
$stmt = $pdo->prepare('SELECT * FROM orders WHERE id=? AND user_id=?');
$stmt->execute([$id, $uid]);
$order = $stmt->fetch();
if (!$order) {
    flash_set('error', 'Commande introuvable.');
    redirect('/orders.php');
}

$commercialOk = commercial_ready($pdo);
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!csrf_valid()) {
        flash_set('error', 'Votre session a expiré. Réessayez.');
    } elseif (($_POST['action'] ?? '') === 'cancel') {
        $commercialLock = false;
        if ($commercialOk) {
            $currentQuote = commercial_quote($pdo, $id);
            if ($currentQuote && in_array($currentQuote['status'], ['sent', 'accepted'], true)) $commercialLock = true;
            $paymentCheck = $pdo->prepare("SELECT COUNT(*) FROM order_payments WHERE order_id=? AND status IN ('pending','received')");
            $paymentCheck->execute([$id]);
            if ((int) $paymentCheck->fetchColumn() > 0) $commercialLock = true;
        }
        if ($commercialLock) {
            flash_set('error', 'Un devis a été envoyé ou accepté, ou un paiement est engagé. Contactez Softener Lab pour demander l’annulation.');
        } else {
            $upd = $pdo->prepare("UPDATE orders SET status='cancelled' WHERE id=? AND user_id=? AND status='pending'");
            $upd->execute([$id, $uid]);
            if ($upd->rowCount() > 0) {
                log_order_event($pdo, $id, 'cancelled', 'Annulée par le membre.');
                flash_set('success', 'Votre commande a été annulée.');
            } else flash_set('error', 'Cette commande ne peut plus être annulée : elle est déjà prise en charge.');
        }
    } elseif (!$commercialOk) {
        flash_set('error', 'La gestion du devis est momentanément indisponible.');
    } elseif (in_array(($_POST['action'] ?? ''), ['accept_quote', 'refuse_quote'], true)) {
        $decision = (string) $_POST['action'];
        $reason = trim((string) ($_POST['response_note'] ?? ''));
        if (mb_strlen($reason) > 1000) {
            flash_set('error', 'Votre commentaire ne doit pas dépasser 1000 caractères.');
        } else {
            try {
                $pdo->beginTransaction();
                $qStmt = $pdo->prepare('SELECT * FROM order_quotes WHERE order_id=? FOR UPDATE');
                $qStmt->execute([$id]);
                $q = $qStmt->fetch();
                if (!$q || $q['status'] !== 'sent') throw new RuntimeException('Ce devis n’est plus disponible pour une réponse.');
                if ($q['expires_at'] && $q['expires_at'] < date('Y-m-d')) {
                    $pdo->prepare("UPDATE order_quotes SET status='expired', responded_at=NOW() WHERE id=?")->execute([$q['id']]);
                    throw new RuntimeException('La période de validité de ce devis est dépassée.');
                }
                if ($order['status'] === 'cancelled') throw new RuntimeException('Une commande annulée ne peut pas faire l’objet d’une acceptation de devis.');
                if ($decision === 'accept_quote') {
                    $pdo->prepare("UPDATE order_quotes SET status='accepted', accepted_version=version, responded_at=NOW(), response_note=NULL WHERE id=?")->execute([$q['id']]);
                    $title = 'Devis accepté';
                    $msg = 'Le membre ' . $user['full_name'] . ' a accepté le devis ' . order_ref($id) . ' (version ' . (int) $q['version'] . ').';
                    $mailSubject = '[Softener Lab] Devis accepté — ' . order_ref($id);
                } else {
                    $pdo->prepare("UPDATE order_quotes SET status='refused', responded_at=NOW(), response_note=? WHERE id=?")->execute([$reason !== '' ? $reason : null, $q['id']]);
                    $title = 'Devis refusé';
                    $msg = 'Le membre ' . $user['full_name'] . ' a refusé le devis ' . order_ref($id) . '.' . ($reason !== '' ? ' Motif : ' . $reason : '');
                    $mailSubject = '[Softener Lab] Devis refusé — ' . order_ref($id);
                }
                $pdo->commit();
                notify_admins($pdo, 'order_quote', $title . ' · ' . order_ref($id), $msg, '/admin-order.php?id=' . $id);
                $body = '<p>' . mail_h($msg) . '</p><p>Commande : <strong>' . mail_h(order_ref($id)) . ' — ' . mail_h($order['title']) . '</strong></p>';
                send_html_email(SMTP_FROM, SMTP_FROM_NAME, $mailSubject,
                    email_layout($title, $body, ['Ouvrir la commande', SITE_URL . '/admin-order.php?id=' . $id]), $msg);
                flash_set('success', $decision === 'accept_quote' ? 'Merci. Votre acceptation du devis a été enregistrée.' : 'Votre réponse a été transmise à Softener Lab.');
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                flash_set('error', $e instanceof RuntimeException ? $e->getMessage() : 'Votre réponse n’a pas pu être enregistrée.');
                if (!$e instanceof RuntimeException) error_log('Softener Lab quote response: ' . $e->getMessage());
            }
        }
    }
    redirect('/order.php?id=' . $id);
}

$ref = order_ref($order['id']);
$status = $order['status'];
$steps = ['pending' => 'Reçue', 'in_progress' => 'En cours', 'delivered' => 'Livrée'];
$stepKeys = array_keys($steps);
$currentIndex = array_search($status, $stepKeys, true);
$events = get_order_events($pdo, $id);
$quote = $commercialOk ? commercial_quote($pdo, $id) : null;
if ($quote && $quote['status'] === 'sent' && $quote['expires_at'] && $quote['expires_at'] < date('Y-m-d')) {
    $pdo->prepare("UPDATE order_quotes SET status='expired', responded_at=NOW() WHERE id=? AND status='sent'")->execute([$quote['id']]);
    $quote = commercial_quote($pdo, $id);
}
$payments = $commercialOk && $quote ? commercial_payments($pdo, $id) : [];
$paidTotal = $commercialOk && $quote ? commercial_paid_total($pdo, $id) : 0.0;
$remaining = $quote ? max(0, round((float) $quote['amount_eur'] - $paidTotal, 2)) : 0.0;

member_page_start($ref, $order['title'], 'Commande ' . $ref . ' · ' . order_category_label($order['category']), 'orders');
?>
    <p class="back-link"><a href="/orders.php">← Toutes mes commandes</a></p>
    <?php if ($status === 'cancelled'): ?>
      <div class="alert alert--info">Cette commande a été annulée.</div>
    <?php else: ?>
      <ol class="order-steps" aria-label="Avancement de la commande"><?php foreach ($stepKeys as $i => $key): ?>
        <li class="<?= $i < $currentIndex ? 'is-done' : ($i === $currentIndex ? 'is-current' : '') ?>"><?= e($steps[$key]) ?></li>
      <?php endforeach; ?></ol>
    <?php endif; ?>

    <?php if (!empty($order['admin_note'])): ?><div class="admin-note"><strong>Message de Softener Lab</strong><p><?= nl2br(e($order['admin_note'])) ?></p></div><?php endif; ?>

    <div class="order-detail">
      <div>
        <div class="content-card"><h3>Votre besoin</h3><p class="order-brief"><?= nl2br(e($order['brief'])) ?></p></div>

        <section class="commercial-panel">
          <div class="commercial-panel__head"><div><span class="eyebrow-line"><span class="dot"></span> DEVIS & PAIEMENTS</span><h2 class="member-h2">Votre devis</h2></div>
            <?php if ($quote): ?><span class="badge <?= $quote['status']==='accepted' ? 'badge--ok' : 'badge--pending' ?>"><?= e(commercial_quote_label($quote['status'])) ?></span><?php endif; ?>
          </div>
          <?php if (!$commercialOk): ?>
            <p class="form-hint">Les informations commerciales sont temporairement indisponibles. Vous pouvez toujours consulter le suivi de production.</p>
          <?php elseif (!$quote): ?>
            <div class="empty-state"><p>Votre demande est en cours d’étude. Le devis apparaîtra ici dès qu’il sera prêt.</p></div>
          <?php else: ?>
            <div class="commercial-summary">
              <div><span>Montant total</span><strong><?= e(commercial_eur($quote['amount_eur'])) ?></strong></div>
              <div><span>Version du devis</span><strong>v<?= (int) $quote['version'] ?></strong></div>
              <?php if ($quote['delivery_days']): ?><div><span>Délai estimé</span><strong><?= (int) $quote['delivery_days'] ?> jours</strong></div><?php endif; ?>
            </div>
            <?php if ($quote['expires_at']): ?><p class="commercial-validity">Valable jusqu’au <?= e(fr_date($quote['expires_at'])) ?>.</p><?php endif; ?>
            <?php if ($quote['conditions']): ?><div class="commercial-conditions"><h3>Détails et conditions</h3><p><?= nl2br(e($quote['conditions'])) ?></p></div><?php endif; ?>
            <?php if ($quote['payment_mode'] === 'deposit'): ?><p class="commercial-validity">Modalité prévue : acompte de <?= e(commercial_eur($quote['deposit_amount_eur'])) ?>, puis règlement du solde.</p><?php else: ?><p class="commercial-validity">Modalité prévue : paiement intégral.</p><?php endif; ?>

            <?php if ($quote['status'] === 'sent'): ?>
              <div class="alert alert--info">Merci de vérifier le montant, les prestations et les conditions avant de répondre.</div>
              <form class="commercial-response" method="post" action="/order.php?id=<?= (int) $id ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="accept_quote">
                <button type="submit" class="btn-primary">Accepter le devis</button>
              </form>
              <form class="commercial-response commercial-response--refuse" method="post" action="/order.php?id=<?= (int) $id ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="refuse_quote">
                <label for="response_note">Si vous le souhaitez, précisez pourquoi vous refusez le devis (facultatif).</label>
                <textarea id="response_note" name="response_note" maxlength="1000" rows="3"></textarea>
                <button type="submit" class="btn-outline">Refuser le devis</button>
              </form>
            <?php elseif ($quote['status'] === 'accepted'): ?>
              <div class="alert alert--success">Vous avez accepté la version <?= (int) $quote['accepted_version'] ?> de ce devis. Les liens de paiement sont affichés ci-dessous lorsqu’ils sont ajoutés par Softener Lab.</div>
              <div class="commercial-summary"><div><span>Montant déjà réglé</span><strong><?= e(commercial_eur($paidTotal)) ?></strong></div><div><span>Solde restant</span><strong><?= e(commercial_eur($remaining)) ?></strong></div><div><span>État du règlement</span><strong><?= e(commercial_payment_progress($quote, $paidTotal, $payments)) ?></strong></div></div>
              <?php if ($payments): ?>
                <div class="commercial-payments"><h3>Vos règlements</h3>
                  <?php foreach ($payments as $payment): ?>
                    <div class="commercial-payment">
                      <div><strong><?= e(commercial_payment_type_label($payment['payment_type'])) ?></strong><span><?= e(commercial_eur($payment['amount_eur'])) ?> · <?= e(commercial_payment_label($payment['status'])) ?></span><?php if ($payment['status'] === 'received' && $payment['received_at']): ?><small>Confirmé le <?= e(fr_date($payment['received_at'])) ?></small><?php endif; ?><?php if ($payment['note']): ?><small><?= e($payment['note']) ?></small><?php endif; ?></div>
                      <?php if ($payment['status'] === 'pending'): ?><a class="btn-primary btn-small" href="<?= e($payment['payment_url']) ?>" target="_blank" rel="noopener noreferrer">Payer maintenant</a><?php endif; ?>
                    </div>
                  <?php endforeach; ?>
                </div>
              <?php else: ?><p class="form-hint">Aucun lien de paiement n’a encore été ajouté. Vous serez averti dès qu’il sera disponible.</p><?php endif; ?>
            <?php elseif ($quote['status'] === 'refused'): ?>
              <div class="alert alert--info">Vous avez refusé ce devis. Softener Lab peut revenir vers vous avec une nouvelle proposition.</div>
              <?php if ($quote['response_note']): ?><p class="commercial-validity">Votre commentaire : <?= e($quote['response_note']) ?></p><?php endif; ?>
            <?php elseif ($quote['status'] === 'expired'): ?>
              <div class="alert alert--info">La validité de ce devis est arrivée à expiration. Contactez Softener Lab pour demander une actualisation.</div>
            <?php else: ?>
              <div class="alert alert--info">Ce devis est en préparation et n’a pas encore été envoyé.</div>
            <?php endif; ?>
          <?php endif; ?>
        </section>

        <?php if ($events): ?><div class="content-card" style="margin-top:24px;"><h3>Historique de production</h3><ul class="order-history">
          <?php foreach (array_reverse($events) as $ev): ?><li><span class="order-history__status"><?= e(order_statuses()[$ev['status']]['label'] ?? $ev['status']) ?></span><span class="order-history__date"><?= e(fr_date($ev['created_at'])) ?> à <?= e(date('H:i', strtotime($ev['created_at']))) ?></span><?php if ($ev['note']): ?><p class="order-history__note"><?= nl2br(e($ev['note'])) ?></p><?php endif; ?></li><?php endforeach; ?>
        </ul></div><?php endif; ?>
      </div>

      <aside class="content-card"><h3>Détails</h3><dl class="order-facts">
        <dt>Statut</dt><dd><?= order_badge($status) ?></dd><dt>Service</dt><dd><?= e($order['service']) ?></dd>
        <dt>Reçue le</dt><dd><?= e(fr_date($order['created_at'])) ?></dd>
        <?php if ($order['deadline']): ?><dt>Échéance souhaitée</dt><dd><?= e(fr_date($order['deadline'])) ?></dd><?php endif; ?>
        <?php if ($order['updated_at'] !== $order['created_at']): ?><dt>Dernière mise à jour</dt><dd><?= e(fr_date($order['updated_at'])) ?></dd><?php endif; ?>
      </dl>
      <?php if ($status === 'pending'): ?><form method="post" action="/order.php?id=<?= (int) $id ?>" class="order-actions"><?= csrf_field() ?><input type="hidden" name="action" value="cancel"><button type="submit" class="btn-outline btn-small">Annuler la commande</button></form>
      <?php elseif ($status === 'in_progress'): ?><p class="form-hint">Une précision à ajouter ? <a href="/contact.html">Écrivez-nous</a>.</p>
      <?php elseif (in_array($status, ['delivered','cancelled'], true)): ?><div class="order-actions"><a class="btn-outline btn-small" href="/orders.php?new=1&amp;reorder=<?= (int) $order['id'] ?>">Recommander ce service</a></div><?php endif; ?>
      </aside>
    </div>
<?php member_page_end(); ?>
