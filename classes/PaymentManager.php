<?php
class PaymentManager {
    private $conn;
    private $school_id;
    private $user_type;

    public function __construct($conn, $school_id, $user_type) {
        $this->conn = $conn;
        $this->school_id = $school_id;
        $this->user_type = $user_type;
    }

    public function validateFeeData($data) {
        $errors = [];
        $validated = [];

        // Validate title
        $title = trim($data['title'] ?? '');
        if (empty($title)) {
            $errors['title'] = "Fee title is required";
        } elseif (strlen($title) > 100) {
            $errors['title'] = "Title must be less than 100 characters";
        } elseif (!preg_match('/^[a-zA-Z0-9\s\-\.\,\/]+$/', $title)) {
            $errors['title'] = "Title contains invalid characters";
        }
        $validated['title'] = $title;

        // Validate amount
        $amount = $data['amount'] ?? 0;
        if (empty($amount)) {
            $errors['amount'] = "Amount is required";
        } elseif (!is_numeric($amount)) {
            $errors['amount'] = "Amount must be a number";
        } elseif ($amount <= 0) {
            $errors['amount'] = "Amount must be greater than 0";
        } elseif ($amount > 100000) {
            $errors['amount'] = "Amount is too large";
        }
        $validated['amount'] = $amount;

        return ['errors' => $errors, 'validated' => $validated];
    }

    public function addFee($class_id, $title, $amount) {
        $stmt = $this->conn->prepare("INSERT INTO payments (school_id, class_id, title, amount) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("iisd", $this->school_id, $class_id, $title, $amount);
        return $stmt->execute();
    }

    public function updateFee($id, $title, $amount) {
        $stmt = $this->conn->prepare("UPDATE payments SET title=?, amount=? WHERE id=? AND school_id=?");
        $stmt->bind_param("sdii", $title, $amount, $id, $this->school_id);
        return $stmt->execute();
    }

    public function deleteFee($id) {
        $stmt = $this->conn->prepare("DELETE FROM payments WHERE id=? AND school_id=?");
        $stmt->bind_param("ii", $id, $this->school_id);
        return $stmt->execute();
    }

    public function getClasses() {
        $query = "SELECT * FROM classes " . 
                 ($this->user_type !== 'superadmin' ? "WHERE school_id={$this->school_id}" : "") . 
                 " ORDER BY grade ASC";
        return $this->conn->query($query);
    }

    public function getFees($class_id) {
        $stmt = $this->conn->prepare("SELECT * FROM payments WHERE class_id=? AND school_id=? ORDER BY id DESC");
        $stmt->bind_param("ii", $class_id, $this->school_id);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function getTotalFees($class_id) {
        $stmt = $this->conn->prepare("SELECT SUM(amount) as total FROM payments WHERE class_id=? AND school_id=?");
        $stmt->bind_param("ii", $class_id, $this->school_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc()['total'] ?? 0;
    }
}
?>