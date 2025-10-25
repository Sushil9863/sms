<?php
session_start();
include '../partials/dbconnect.php';

$student_id = $_GET['student_id'] ?? 0;
$fee_id = $_GET['fee_id'] ?? 0;
$transaction_uuid = $_GET['transaction_uuid'] ?? '';

// Record failed payment with minimal columns
$transaction_data = $_SESSION['esewa_transaction_data'] ?? [];

try {
    $stmt = $conn->prepare("
        INSERT INTO payment_transactions 
        (student_id, fee_id, amount, payment_method, notes) 
        VALUES (?, ?, ?, 'online', ?)
    ");
    $amount = $transaction_data['amount'] ?? 0;
    $notes = "Payment Failed - eSewa Ref: " . $transaction_uuid;
    $stmt->bind_param("iids", $student_id, $fee_id, $amount, $notes);
    $stmt->execute();
    
} catch (Exception $e) {
    // If that fails, try without notes
    try {
        $stmt = $conn->prepare("
            INSERT INTO payment_transactions 
            (student_id, fee_id, amount, payment_method) 
            VALUES (?, ?, ?, 'online')
        ");
        $amount = $transaction_data['amount'] ?? 0;
        $stmt->bind_param("iid", $student_id, $fee_id, $amount);
        $stmt->execute();
    } catch (Exception $e2) {
        // Just log the error
        error_log("Failed to insert failed payment: " . $e2->getMessage());
    }
}

// Clear session data
unset($_SESSION['esewa_transaction_data']);

$_SESSION['payment_message'] = "Payment was cancelled or failed. Please try again.";
$_SESSION['payment_success'] = false;

header("Location: student_payments.php?student_id=" . $student_id);
exit();
?>