<?php
// includes/commercial.php — devis et paiements manuels en EUR, indépendants du suivi de production.
require_once __DIR__ . '/orders.php';
require_once __DIR__ . '/notifications.php';

function commercial_ready(PDO $pdo): bool {
    static $ready = null;
    if ($ready !== null) return $ready;
    try {
        $pdo->query('SELECT 1 FROM order_quotes LIMIT 1');
        $pdo->query('SELECT 1 FROM order_quote_versions LIMIT 1');
        $pdo->query('SELECT 1 FROM order_payments LIMIT 1');
        return $ready = true;
    } catch (Throwable $e) {
        error_log('Softener Lab : tables commerciales absentes — importe sql/commercial-migration.sql. ' . $e->getMessage());
        return $ready = false;
    }
}

function commercial_quote(PDO $pdo, int $orderId): ?array {
    $stmt = $pdo->prepare('SELECT * FROM order_quotes WHERE order_id = ? LIMIT 1');
    $stmt->execute([$orderId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function commercial_payments(PDO $pdo, int $orderId): array {
    $stmt = $pdo->prepare('SELECT * FROM order_payments WHERE order_id = ? ORDER BY created_at ASC, id ASC');
    $stmt->execute([$orderId]);
    return $stmt->fetchAll();
}

function commercial_paid_total(PDO $pdo, int $orderId): float {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount_eur),0) FROM order_payments WHERE order_id = ? AND status = 'received'");
    $stmt->execute([$orderId]);
    return (float) $stmt->fetchColumn();
}

function commercial_reserved_total(PDO $pdo, int $orderId): float {
    $stmt = $pdo->prepare("SELECT COALESCE(SUM(amount_eur),0) FROM order_payments WHERE order_id = ? AND status IN ('pending','received')");
    $stmt->execute([$orderId]);
    return (float) $stmt->fetchColumn();
}

function commercial_eur($amount): string {
    return number_format((float) $amount, 2, ',', ' ') . ' €';
}


function commercial_payment_progress(array $quote, float $paid, array $payments = []): string {
    $total = (float) $quote['amount_eur'];
    if ($paid + 0.001 >= $total) return 'Payée';
    if ($paid > 0.001) {
        if ($quote['payment_mode'] === 'deposit'
            && abs($paid - (float) $quote['deposit_amount_eur']) <= 0.001) return 'Acompte payé';
        return 'Paiement partiel';
    }
    foreach ($payments as $payment) {
        if ($payment['status'] === 'pending') return 'Paiement en attente';
    }
    return 'À régler';
}

function commercial_quote_label(?string $status): string {
    return [
        'draft' => 'Brouillon', 'sent' => 'Devis envoyé', 'accepted' => 'Devis accepté',
        'refused' => 'Devis refusé', 'expired' => 'Devis expiré',
    ][$status ?? ''] ?? 'Aucun devis';
}

function commercial_payment_label(string $status): string {
    return ['pending' => 'En attente', 'received' => 'Reçu', 'cancelled' => 'Annulé'][$status] ?? $status;
}

function commercial_payment_type_label(string $type): string {
    return ['full' => 'Paiement intégral', 'deposit' => 'Acompte', 'balance' => 'Solde'][$type] ?? $type;
}

function commercial_valid_payment_url(string $url): bool {
    if (strlen($url) > 2000 || !filter_var($url, FILTER_VALIDATE_URL)) return false;
    $parts = parse_url($url);
    return is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https'
        && !empty($parts['host']) && empty($parts['user']) && empty($parts['pass']);
}

function commercial_snapshot(PDO $pdo, array $quote, int $adminId): void {
    $stmt = $pdo->prepare(
        'INSERT INTO order_quote_versions
         (quote_id, version, amount_eur, delivery_days, conditions, payment_mode, deposit_amount_eur, expires_at, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $stmt->execute([
        $quote['id'], $quote['version'], $quote['amount_eur'], $quote['delivery_days'],
        $quote['conditions'], $quote['payment_mode'], $quote['deposit_amount_eur'],
        $quote['expires_at'], $adminId
    ]);
}

function commercial_notify_member(PDO $pdo, array $order, string $title, string $message): void {
    notify_user($pdo, (int) $order['user_id'], 'order_quote', $title, $message, '/order.php?id=' . (int) $order['id']);
}
