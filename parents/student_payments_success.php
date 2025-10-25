<?php
session_start();
include '../partials/dbconnect.php';

// Temporary EsewaPayment class
class EsewaPayment {
    private $secretKey;
    private $productCode;
    private $baseUrl;
    
    public function __construct($isProduction = false) {
        if ($isProduction) {
            $this->baseUrl = 'https://epay.esewa.com.np';
            $this->productCode = 'YOUR_LIVE_MERCHANT_CODE';
            $this->secretKey = 'YOUR_LIVE_SECRET_KEY';
        } else {
            $this->baseUrl = 'https://rc-epay.esewa.com.np';
            $this->productCode = 'EPAYTEST';
            $this->secretKey = '8gBm/:&EnhH.1/q';
        }
    }
    
    public function verifySignature($data) {
        if (!isset($data['signature'])) {
            return false;
        }
        
        $receivedSignature = $data['signature'];
        $message = "total_amount={$data['total_amount']},transaction_uuid={$data['transaction_uuid']},product_code={$data['product_code']}";
        $generatedSignature = base64_encode(hash_hmac('sha256', $message, $this->secretKey, true));
        
        return hash_equals($generatedSignature, $receivedSignature);
    }
}

// Get parameters from both GET and POST
$student_id = $_GET['oid'] ?? $_POST['oid'] ?? 0;
$fee_id = $_GET['fee_id'] ?? $_POST['fee_id'] ?? 0;
$transaction_uuid = $_GET['transaction_uuid'] ?? $_POST['transaction_uuid'] ?? '';

// Get the data from eSewa - eSewa usually sends data via POST
$data = $_POST;

// If no POST data, check for GET parameters (fallback)
if (empty($data)) {
    $data = $_GET;
}

// Debug logging (remove in production)
error_log("eSewa Callback Data: " . print_r($data, true));
error_log("Student ID: $student_id, Fee ID: $fee_id");

// Initialize eSewa
$esewa = new EsewaPayment(false);

$success = false;
$message = '';

if (!empty($data)) {
    if (isset($data['status']) && strtoupper($data['status']) === 'COMPLETE') {
        
        if ($esewa->verifySignature($data)) {
            // Start transaction
            $conn->begin_transaction();
            
            try {
                // Get the fee record
                $stmt = $conn->prepare("SELECT * FROM fees WHERE id = ? AND student_id = ?");
                $stmt->bind_param("ii", $fee_id, $student_id);
                $stmt->execute();
                $fee = $stmt->get_result()->fetch_assoc();
                
                if ($fee) {
                    $paid_amount = floatval($data['total_amount']);
                    $new_paid = floatval($fee['paid_amount']) + $paid_amount;
                    $new_due = floatval($fee['due_amount']) - $paid_amount;
                    
                    // Determine status
                    if ($new_due <= 0) {
                        $status = 'paid';
                        $new_due = 0; // Ensure due amount doesn't go negative
                    } else {
                        $status = 'partial';
                    }
                    
                    // Update the fee record
                    $update_stmt = $conn->prepare("
                        UPDATE fees 
                        SET paid_amount = ?, due_amount = ?, status = ?, last_payment_date = NOW() 
                        WHERE id = ?
                    ");
                    $update_stmt->bind_param("ddsi", $new_paid, $new_due, $status, $fee_id);
                    
                    if (!$update_stmt->execute()) {
                        throw new Exception("Failed to update fee record");
                    }
                    
                    // Record in esewa_transactions table
                    $esewa_stmt = $conn->prepare("
                        INSERT INTO esewa_transactions 
                        (school_id, student_id, fee_id, transaction_uuid, transaction_code, 
                         amount, status, payment_method, payment_date, created_at) 
                        VALUES (?, ?, ?, ?, ?, ?, 'completed', 'esewa', NOW(), NOW())
                    ");
                    
                    $school_id = 1; // You might need to get this from session or fee record
                    $transaction_code = $data['transaction_code'] ?? '';
                    
                    $esewa_stmt->bind_param("iiisss", 
                        $school_id, 
                        $student_id, 
                        $fee_id, 
                        $transaction_uuid,
                        $transaction_code,
                        $paid_amount
                    );
                    
                    if (!$esewa_stmt->execute()) {
                        throw new Exception("Failed to insert eSewa transaction record");
                    }
                    
                    // Record in payment_transactions table
                    $payment_stmt = $conn->prepare("
                        INSERT INTO payment_transactions 
                        (school_id, student_id, fee_id, amount, payment_date, 
                         payment_method, notes, created_by, created_at) 
                        VALUES (?, ?, ?, ?, NOW(), 'online', ?, 'esewa_gateway', NOW())
                    ");
                    
                    $notes = "eSewa Payment - Ref: " . ($transaction_code ?: $transaction_uuid);
                    $payment_stmt->bind_param("iiids", 
                        $school_id, 
                        $student_id, 
                        $fee_id, 
                        $paid_amount,
                        $notes
                    );
                    
                    if (!$payment_stmt->execute()) {
                        // Don't throw error for this, just log it
                        error_log("Failed to insert payment transaction: " . $payment_stmt->error);
                    }
                    
                    // Commit transaction
                    $conn->commit();
                    
                    $success = true;
                    $message = "Payment of Rs. " . number_format($paid_amount, 2) . " completed successfully!";
                    
                } else {
                    throw new Exception("Fee record not found");
                }
                
            } catch (Exception $e) {
                // Rollback transaction on error
                $conn->rollback();
                $message = "Payment processing failed: " . $e->getMessage();
                error_log("Payment Error: " . $e->getMessage());
            }
            
        } else {
            $message = "Payment verification failed. Signature mismatch.";
            error_log("eSewa signature verification failed");
        }
    } else {
        $message = "Payment was not completed or was cancelled. Status: " . ($data['status'] ?? 'unknown');
    }
} else {
    $message = "No payment data received from eSewa.";
}

// Clear session data
if (isset($_SESSION['esewa_transaction_data'])) {
    unset($_SESSION['esewa_transaction_data']);
}

// Store message in session for display
$_SESSION['payment_message'] = $message;
$_SESSION['payment_success'] = $success;

// Debug output for testing (remove in production)
if (isset($_GET['debug'])) {
    echo "<h2>Payment Result</h2>";
    echo "<p>Success: " . ($success ? 'Yes' : 'No') . "</p>";
    echo "<p>Message: " . $message . "</p>";
    echo "<p>Student ID: " . $student_id . "</p>";
    echo "<p>Fee ID: " . $fee_id . "</p>";
    echo "<pre>Data: " . print_r($data, true) . "</pre>";
    exit;
}

// Redirect back to payments page
header("Location: student_payments.php?student_id=" . $student_id);
exit();
?>