<?php
session_start();
// In your payment initiation file, store the transaction data
$_SESSION['esewa_transaction_data'] = [
    'student_id' => $student_id,
    'fee_id' => $fee_id,
    'amount' => $amount,
    'timestamp' => time()
];
include '../partials/dbconnect.php';

// Temporary: Put the EsewaPayment class directly in this file to avoid path issues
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
    
    public function generateSignature($total_amount, $transaction_uuid, $product_code) {
        $message = "total_amount={$total_amount},transaction_uuid={$transaction_uuid},product_code={$product_code}";
        $hash = hash_hmac('sha256', $message, $this->secretKey, true);
        return base64_encode($hash);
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
    
    public function getProductCode() {
        return $this->productCode;
    }
    
    public function getBaseUrl() {
        return $this->baseUrl;
    }
}

// Check if student ID is provided
$school_id = $_GET['school_id'] ?? 0;
$student_id = $_GET['student_id'] ?? 0;
$fee_id = $_GET['fee_id'] ?? 0;
$amount = $_GET['amount'] ?? 0;

if (!$student_id || !$fee_id || !$amount) {
    die("Invalid request parameters");
}

// Validate the fee belongs to the student
$stmt = $conn->prepare("SELECT * FROM fees WHERE id = ? AND student_id = ?");
$stmt->bind_param("ii", $fee_id, $student_id);
$stmt->execute();
$fee = $stmt->get_result()->fetch_assoc();

if (!$fee) {
    die("Fee not found for this student");
}

if ($fee['due_amount'] < $amount) {
    die("Payment amount exceeds due amount");
}

// Initialize eSewa
$esewa = new EsewaPayment(false); // false for development

// Generate unique transaction ID
$transaction_uuid = uniqid('STD_' . $student_id . '_');

// Prepare payment data
$paymentData = [
    'amount' => $amount,
    'tax_amount' => 0,
    'total_amount' => $amount,
    'transaction_uuid' => $transaction_uuid,
    'product_code' => $esewa->getProductCode(),
    'product_service_charge' => 0,
    'product_delivery_charge' => 0,
    'success_url' => 'http://' . $_SERVER['HTTP_HOST'] . '/sms/parents/student_payments_success.php?school_id=' .$school_id.'&student_id=' . $student_id . '&fee_id=' . $fee_id . '&transaction_uuid=' . $transaction_uuid.'&',
    'failure_url' => 'http://' . $_SERVER['HTTP_HOST'] . '/sms/parents/student_payments_failure.php?school_id=' .$school_id.'&student_id=' . $student_id . '&fee_id=' . $fee_id . '&transaction_uuid=' . $transaction_uuid,
    'signed_field_names' => 'total_amount,transaction_uuid,product_code'
];

// Generate signature
$paymentData['signature'] = $esewa->generateSignature(
    $paymentData['total_amount'],
    $paymentData['transaction_uuid'], 
    $paymentData['product_code']
);

// Store transaction in session only (no database insert for pending payments)
$_SESSION['esewa_transaction_data'] = [
    'student_id' => $student_id,
    'fee_id' => $fee_id,
    'amount' => $amount,
    'transaction_uuid' => $transaction_uuid,
    'school_id' => $_SESSION['school_id'] ?? 0,
    'created_by' => $_SESSION['username'] ?? 'parent'
];

?>
<!DOCTYPE html>
<html>
<head>
    <title>Redirecting to eSewa...</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="bg-gray-100">
    <div class="min-h-screen flex items-center justify-center">
        <div class="bg-white p-8 rounded-lg shadow-md max-w-md w-full">
            <div class="text-center">
                <div class="animate-spin rounded-full h-12 w-12 border-b-2 border-blue-600 mx-auto mb-4"></div>
                <h2 class="text-xl font-semibold text-gray-800 mb-2">Redirecting to eSewa</h2>
                <p class="text-gray-600 mb-4">Please wait while we redirect you to the payment gateway...</p>
                
                <!-- Debug info -->
                <div class="bg-yellow-50 p-3 rounded mb-4 text-left text-sm">
                    <strong>Transaction Details:</strong><br>
                    Amount: Rs. <?= $amount ?><br>
                    Transaction ID: <?= $transaction_uuid ?><br>
                    Student ID: <?= $student_id ?>
                </div>
                
                <!-- Auto-submit form -->
                <form id="esewaForm" action="<?= $esewa->getBaseUrl() ?>/api/epay/main/v2/form" method="POST">
                    <?php foreach ($paymentData as $key => $value): ?>
                        <input type="hidden" name="<?= $key ?>" value="<?= htmlspecialchars($value) ?>">
                    <?php endforeach; ?>
                </form>
                
                <script>
                    document.getElementById('esewaForm').submit();
                </script>
                
                <p class="text-sm text-gray-500 mt-4">If you are not redirected automatically, 
                   <a href="javascript:void(0)" onclick="document.getElementById('esewaForm').submit()" class="text-blue-600 hover:underline">click here</a>.
                </p>
            </div>
        </div>
    </div>
</body>
</html>