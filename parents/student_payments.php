<?php
session_start();
// Display payment messages
if (isset($_SESSION['payment_message'])) {
    if ($_SESSION['payment_success']) {
        $success_message = $_SESSION['payment_message'];
    } else {
        $errors['payment'] = $_SESSION['payment_message'];
    }
    // Clear the session messages
    unset($_SESSION['payment_message']);
    unset($_SESSION['payment_success']);
}
include '../partials/dbconnect.php';
class StudentPayments
{
    private $conn;
    private $student_id;
    private $school_id;
    private $student;
    private $fees;
    private $payments;

    public function __construct($db_connection, $student_id, $school_id)
    {
        $this->conn = $db_connection;
        $this->student_id = $student_id;
        $this->school_id = $school_id;
    }

    public function loadStudent()
    {
        $stmt = $this->conn->prepare("
            SELECT s.*, c.grade, c.section 
            FROM students s 
            JOIN classes c ON s.class_id = c.id 
            WHERE s.id = ? AND s.school_id = ?
        ");
        $stmt->bind_param("ii", $this->student_id, $this->school_id);
        $stmt->execute();
        $this->student = $stmt->get_result()->fetch_assoc();

        if (!$this->student) {
            throw new Exception("Student not found or you don't have permission to view this student.");
        }

        return $this->student;
    }

    public function getStudent()
    {
        return $this->student;
    }

    public function loadFees()
    {
        $class_id = $this->student['class_id'];
        $stmt = $this->conn->prepare("
            SELECT * FROM fees 
            WHERE student_id = ? AND class_id = ? AND school_id = ?
            ORDER BY status, fee_title
        ");
        $stmt->bind_param("iii", $this->student_id, $class_id, $this->school_id);
        $stmt->execute();
        $this->fees = $stmt->get_result();
        return $this->fees;
    }

    public function loadPaymentHistory()
    {
        $stmt = $this->conn->prepare("
            SELECT pt.*, f.fee_title 
            FROM payment_transactions pt
            JOIN fees f ON pt.fee_id = f.id
            WHERE pt.student_id = ? AND pt.school_id = ?
            ORDER BY pt.payment_date DESC, pt.created_at DESC
            LIMIT 50
        ");
        $stmt->bind_param("ii", $this->student_id, $this->school_id);
        $stmt->execute();
        $this->payments = $stmt->get_result();
        return $this->payments;
    }

    public function calculateTotals()
    {
        $total_fees = 0;
        $total_paid = 0;
        $total_due = 0;

        $this->fees->data_seek(0);
        while ($fee = $this->fees->fetch_assoc()) {
            $total_fees += $fee['total_amount'];
            $total_paid += $fee['paid_amount'];
            $total_due += $fee['due_amount'];
        }

        $this->fees->data_seek(0);

        return [
            'total_fees' => $total_fees,
            'total_paid' => $total_paid,
            'total_due' => $total_due
        ];
    }

    public function processPayment($fee_id, $amount, $notes, $created_by)
    {
        $errors = [];

        // Validate inputs
        if (empty($fee_id)) {
            $errors['fee_id'] = "Please select a fee";
        }

        if (empty($amount) || $amount <= 0) {
            $errors['amount'] = "Please enter a valid payment amount";
        }

        // Get fee details
        $fee = $this->getFeeById($fee_id);

        if (!$fee) {
            $errors['fee_id'] = "Invalid fee selected";
        } elseif ($amount > $fee['due_amount']) {
            $errors['amount'] = "Payment amount cannot exceed due amount (Rs. " . number_format($fee['due_amount'], 2) . ")";
        }

        if (empty($errors)) {
            return $this->executePayment($fee, $amount, $notes, $created_by);
        }

        return ['success' => false, 'errors' => $errors];
    }

    private function getFeeById($fee_id)
    {
        $stmt = $this->conn->prepare("SELECT * FROM fees WHERE id = ? AND student_id = ?");
        $stmt->bind_param("ii", $fee_id, $this->student_id);
        $stmt->execute();
        return $stmt->get_result()->fetch_assoc();
    }

    private function executePayment($fee, $amount, $notes, $created_by)
    {
        try {
            $this->conn->begin_transaction();

            // Calculate new amounts
            $new_paid = $fee['paid_amount'] + $amount;
            $new_due = $fee['due_amount'] - $amount;
            $status = $this->determineStatus($new_paid, $new_due);

            // Update fee record
            $this->updateFee($fee['id'], $new_paid, $new_due, $status);

            // Record transaction
            $this->recordTransaction($fee['id'], $amount, $notes, $created_by);

            $this->conn->commit();

            return [
                'success' => true,
                'message' => "Payment of Rs. " . number_format($amount, 2) . " recorded successfully!"
            ];

        } catch (Exception $e) {
            $this->conn->rollback();
            return [
                'success' => false,
                'errors' => ['database' => "Error recording payment: " . $e->getMessage()]
            ];
        }
    }

    private function determineStatus($paid, $due)
    {
        if ($due <= 0) {
            return 'paid';
        } elseif ($paid > 0) {
            return 'partial';
        } else {
            return 'pending';
        }
    }

    private function updateFee($fee_id, $paid, $due, $status)
    {
        $stmt = $this->conn->prepare("
            UPDATE fees 
            SET paid_amount = ?, due_amount = ?, status = ?, last_payment_date = NOW() 
            WHERE id = ?
        ");
        $stmt->bind_param("ddsi", $paid, $due, $status, $fee_id);
        $stmt->execute();
    }

    private function recordTransaction($fee_id, $amount, $notes, $created_by)
    {
        $payment_date = date('Y-m-d');
        $payment_method = 'online';

        $stmt = $this->conn->prepare("
            INSERT INTO payment_transactions 
            (school_id, student_id, fee_id, amount, payment_date, payment_method, notes, created_by) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $stmt->bind_param("iiidssss", $this->school_id, $this->student_id, $fee_id, $amount, $payment_date, $payment_method, $notes, $created_by);
        $stmt->execute();
    }

    public function getFees()
    {
        return $this->fees;
    }

    public function getPayments()
    {
        return $this->payments;
    }
}


// Check authentication
if (!isset($_SESSION['user_type'])) {
    header("Location: ../login.php");
    exit;
}

$user_type = $_SESSION['user_type'];
$school_id = $_SESSION['school_id'] ?? 0;
$student_id = $_GET['student_id'] ?? 0;

if (!$student_id) {
    header("Location: parents_dashboard.php");
    exit;
}

try {
    $studentPayments = new StudentPayments($conn, $student_id, $school_id);
    $student = $studentPayments->loadStudent();
    $fees = $studentPayments->loadFees();
    $payments = $studentPayments->loadPaymentHistory();
    $totals = $studentPayments->calculateTotals();

    $errors = [];
    $success_message = '';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['add_payment'])) {
        $fee_id = $_POST['fee_id'] ?? 0;
        $amount = $_POST['amount'] ?? 0;
        $notes = $_POST['notes'] ?? '';
        $created_by = $_SESSION['username'] ?? 'system';

        $result = $studentPayments->processPayment($fee_id, $amount, $notes, $created_by);

        if ($result['success']) {
            $success_message = $result['message'];
            // Reload data after successful payment
            $fees = $studentPayments->loadFees();
            $payments = $studentPayments->loadPaymentHistory();
            $totals = $studentPayments->calculateTotals();
        } else {
            $errors = $result['errors'];
        }
    }

} catch (Exception $e) {
    die($e->getMessage());
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <title>Student Payments - <?= htmlspecialchars($student['full_name']) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <script src="https://cdn.jsdelivr.net/npm/jquery@3.6.0/dist/jquery.min.js"></script>
</head>
<?php if (isset($errors['payment'])): ?>
    <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
        <?= htmlspecialchars($errors['payment']) ?>
    </div>
<?php endif; ?>

<body class="bg-gray-100 p-6">
    <div class="max-w-6xl mx-auto bg-white p-6 rounded-lg shadow">
        <!-- Header with student info -->
        <div class="flex justify-between items-start mb-6">
            <div>
                <h1 class="text-2xl font-bold text-gray-700">💰 Student Payments</h1>
                <h2 class="text-xl text-gray-600 mt-1">
                    <?= htmlspecialchars($student['full_name']) ?>
                    (Grade <?= $student['grade'] ?> - <?= $student['section'] ?>)
                </h2>
            </div>
            <a href="parents_dashboard.php" class="bg-gray-500 text-white px-4 py-2 rounded hover:bg-gray-600">
                ← Back to Dashboard
            </a>
        </div>

        <!-- Summary Cards -->
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4 mb-6">
            <div class="bg-blue-50 p-4 rounded-lg border border-blue-100">
                <h3 class="text-sm font-medium text-blue-800">Total Fees</h3>
                <p class="text-2xl font-bold text-blue-900">Rs. <?= number_format($totals['total_fees'], 2) ?></p>
            </div>
            <div class="bg-green-50 p-4 rounded-lg border border-green-100">
                <h3 class="text-sm font-medium text-green-800">Total Paid</h3>
                <p class="text-2xl font-bold text-green-900">Rs. <?= number_format($totals['total_paid'], 2) ?></p>
            </div>
            <div class="bg-red-50 p-4 rounded-lg border border-red-100">
                <h3 class="text-sm font-medium text-red-800">Total Due</h3>
                <p class="text-2xl font-bold text-red-900">Rs. <?= number_format($totals['total_due'], 2) ?></p>
            </div>
        </div>

        <?php if (!empty($success_message)): ?>
            <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
                <?= htmlspecialchars($success_message) ?>
            </div>
        <?php endif; ?>

        <?php if (!empty($errors['database'])): ?>
            <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                <?= htmlspecialchars($errors['database']) ?>
            </div>
        <?php endif; ?>

        <!-- Tabs -->
        <ul class="flex gap-6 border-b mb-4">
            <li>
                <a href="#fees" class="py-2 px-4 border-b-4 border-blue-600 font-bold text-blue-700 tab-link"
                    data-tab="fees">
                    📋 Fee Details
                </a>
            </li>
            <li>
                <a href="#add-payment" class="py-2 px-4 border-transparent text-gray-600 tab-link"
                    data-tab="add-payment">
                    💳 Make Payment
                </a>
            </li>
            <li>
                <a href="#payment-history" class="py-2 px-4 border-transparent text-gray-600 tab-link"
                    data-tab="payment-history">
                    📊 Payment History
                </a>
            </li>
        </ul>

        <!-- Fee Details Tab -->
        <div id="fees-tab" class="tab-content">
            <h2 class="text-xl font-semibold mb-4">Fee Details</h2>

            <?php if ($fees->num_rows > 0): ?>
                <table class="w-full text-sm border mb-6">
                    <thead class="bg-gray-100">
                        <tr>
                            <th class="py-2 px-4 text-left">Fee Title</th>
                            <th class="py-2 px-4 text-center">Total Amount</th>
                            <th class="py-2 px-4 text-center">Paid Amount</th>
                            <th class="py-2 px-4 text-center">Due Amount</th>
                            <th class="py-2 px-4 text-center">Status</th>
                            <th class="py-2 px-4 text-center">Due Date</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($fee = $fees->fetch_assoc()): ?>
                            <tr class="border-t">
                                <td class="py-2 px-4"><?= htmlspecialchars($fee['fee_title']) ?></td>
                                <td class="py-2 px-4 text-center">Rs. <?= number_format($fee['total_amount'], 2) ?></td>
                                <td class="py-2 px-4 text-center">Rs. <?= number_format($fee['paid_amount'], 2) ?></td>
                                <td class="py-2 px-4 text-center">
                                    <span class="<?= $fee['due_amount'] > 0 ? 'text-red-600 font-bold' : 'text-green-600' ?>">
                                        Rs. <?= number_format($fee['due_amount'], 2) ?>
                                    </span>
                                </td>
                                <td class="py-2 px-4 text-center">
                                    <?php
                                    $status_class = [
                                        'pending' => 'bg-yellow-100 text-yellow-800',
                                        'partial' => 'bg-blue-100 text-blue-800',
                                        'paid' => 'bg-green-100 text-green-800'
                                    ];
                                    ?>
                                    <span class="px-2 py-1 rounded text-xs <?= $status_class[$fee['status']] ?>">
                                        <?= ucfirst($fee['status']) ?>
                                    </span>
                                </td>
                                <td class="py-2 px-4 text-center">
                                    <?= $fee['due_date'] ? date('M d, Y', strtotime($fee['due_date'])) : 'N/A' ?>
                                </td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="text-gray-500">No fees found for this student.</p>
            <?php endif; ?>
        </div>

        <!-- Add Payment Tab -->
        <div id="add-payment-tab" class="tab-content hidden">
            <h2 class="text-xl font-semibold mb-4">Make Payment</h2>

            <div class="space-y-4 max-w-md">
                <div>
                    <label for="fee_id" class="block text-sm font-medium text-gray-700 mb-1">Select Fee</label>
                    <select name="fee_id" id="fee_id" class="w-full border px-4 py-2 rounded" required>
                        <option value="">-- Select Fee --</option>
                        <?php
                        $fees->data_seek(0);
                        while ($fee = $fees->fetch_assoc()):
                            if ($fee['due_amount'] > 0): ?>
                                <option value="<?= $fee['id'] ?>" data-due-amount="<?= $fee['due_amount'] ?>">
                                    <?= htmlspecialchars($fee['fee_title']) ?>
                                    (Due: Rs. <?= number_format($fee['due_amount'], 2) ?>)
                                </option>
                            <?php endif;
                        endwhile; ?>
                    </select>
                </div>

                <div>
                    <label for="amount" class="block text-sm font-medium text-gray-700 mb-1">Amount (Rs)</label>
                    <input type="number" step="0.01" name="amount" id="amount" class="w-full border px-4 py-2 rounded"
                        required min="0.01" placeholder="0.00" readonly />
                </div>

                <button type="button" onclick="initiateEsewaPayment()"
                    class="bg-green-600 text-white px-6 py-3 rounded-lg hover:bg-green-700 transition flex items-center justify-center gap-2">
                    <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24">
                        <path
                            d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 14h2v2h-2zm0-8h2v6h-2z" />
                    </svg>
                    Pay with eSewa
                </button>
            </div>
        </div>

        <!-- Payment History Tab -->
        <div id="payment-history-tab" class="tab-content hidden">
            <h2 class="text-xl font-semibold mb-4">Payment History</h2>

            <?php if ($payments->num_rows > 0): ?>
                <table class="w-full text-sm border">
                    <thead class="bg-gray-100">
                        <tr>
                            <th class="py-2 px-4 text-left">Date</th>
                            <th class="py-2 px-4 text-left">Fee</th>
                            <th class="py-2 px-4 text-center">Amount</th>
                            <th class="py-2 px-4 text-center">Method</th>
                            <th class="py-2 px-4 text-left">Notes</th>
                            <th class="py-2 px-4 text-left">Recorded By</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php while ($payment = $payments->fetch_assoc()): ?>
                            <tr class="border-t">
                                <td class="py-2 px-4"><?= date('M d, Y', strtotime($payment['payment_date'])) ?></td>
                                <td class="py-2 px-4"><?= htmlspecialchars($payment['fee_title']) ?></td>
                                <td class="py-2 px-4 text-center">Rs. <?= number_format($payment['amount'], 2) ?></td>
                                <td class="py-2 px-4 text-center">
                                    <?= ucfirst(str_replace('_', ' ', $payment['payment_method'])) ?>
                                </td>
                                <td class="py-2 px-4"><?= htmlspecialchars($payment['notes'] ?: 'N/A') ?></td>
                                <td class="py-2 px-4"><?= htmlspecialchars($payment['created_by']) ?></td>
                            </tr>
                        <?php endwhile; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p class="text-gray-500">No payment history found for this student.</p>
            <?php endif; ?>
        </div>
    </div>

    <script>
        // Tab functionality
        document.querySelectorAll('.tab-link').forEach(link => {
            link.addEventListener('click', function (e) {
                e.preventDefault();

                document.querySelectorAll('.tab-link').forEach(t => {
                    t.classList.remove('border-blue-600', 'font-bold', 'text-blue-700');
                    t.classList.add('border-transparent', 'text-gray-600');
                });

                this.classList.add('border-blue-600', 'font-bold', 'text-blue-700');
                this.classList.remove('border-transparent', 'text-gray-600');

                const tabName = this.getAttribute('data-tab');
                document.querySelectorAll('.tab-content').forEach(content => {
                    content.classList.add('hidden');
                });

                document.getElementById(tabName + '-tab').classList.remove('hidden');
            });
        });

        // Update max amount based on selected fee
        document.getElementById('fee_id').addEventListener('change', function () {
            const selectedOption = this.options[this.selectedIndex];
            if (selectedOption.text) {
                const dueMatch = selectedOption.text.match(/Due: Rs\. ([\d,]+\.\d{2})/);
                if (dueMatch) {
                    const dueAmount = parseFloat(dueMatch[1].replace(/,/g, ''));
                    document.getElementById('amount').max = dueAmount;

                    if (!document.getElementById('amount').value) {
                        document.getElementById('amount').value = dueAmount.toFixed(2);
                    }
                }
            }
        });
    </script>
</body>
<script>
    // Set amount based on selected fee
    document.getElementById('fee_id').addEventListener('change', function () {
        const selectedOption = this.options[this.selectedIndex];
        if (selectedOption) {
            const dueAmount = selectedOption.getAttribute('data-due-amount');
            document.getElementById('amount').value = parseFloat(dueAmount).toFixed(2);
        }
    });

    function initiateEsewaPayment() {
        const feeId = document.getElementById('fee_id').value;
        const amount = document.getElementById('amount').value;

        if (!feeId || !amount) {
            alert('Please select a fee and enter amount');
            return;
        }

        // Create a unique transaction ID
        const transactionUuid = 'STD-' + Date.now() + '-' + Math.random().toString(36).substr(2, 9);

        // In a real application, you would make an AJAX call to your server
        // For this example, we'll generate the signature on the client side (simplified)
        // NOTE: In production, this should be done on the server for security

        // Create form and submit to eSewa
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = 'https://rc-epay.esewa.com.np/api/epay/main/v2/form'; // Use development URL

        const formData = {
            'amount': amount,
            'tax_amount': 0,
            'total_amount': amount,
            'transaction_uuid': transactionUuid,
            'product_code': 'EPAYTEST',
            'product_service_charge': 0,
            'product_delivery_charge': 0,
            'success_url': window.location.origin + '/student_payments_success.php?student_id=<?= $student_id ?>',
            'failure_url': window.location.origin + '/student_payments_failure.php?student_id=<?= $student_id ?>',
            'signed_field_names': 'total_amount,transaction_uuid,product_code',
            'signature': '' // This should be generated server-side
        };

        // Add hidden inputs to form
        Object.keys(formData).forEach(key => {
            const input = document.createElement('input');
            input.type = 'hidden';
            input.name = key;
            input.value = formData[key];
            form.appendChild(input);
        });

        document.body.appendChild(form);
        form.submit();
    }

    // Set amount based on selected fee
document.getElementById('fee_id').addEventListener('change', function() {
    const selectedOption = this.options[this.selectedIndex];
    if (selectedOption) {
        const dueAmount = selectedOption.getAttribute('data-due-amount');
        document.getElementById('amount').value = parseFloat(dueAmount).toFixed(2);
    }
});

function initiateEsewaPayment() {
    const feeId = document.getElementById('fee_id').value;
    const amount = document.getElementById('amount').value;
    const studentId = <?= $student_id ?>;
    
    if (!feeId || !amount) {
        alert('Please select a fee and enter amount');
        return;
    }
    
    if (amount <= 0) {
        alert('Please enter a valid amount');
        return;
    }
    
    // Redirect to eSewa payment processor
    window.location.href = `process_esewa_payment.php?student_id=${studentId}&fee_id=${feeId}&amount=${amount}`;
}
</script>

</html>