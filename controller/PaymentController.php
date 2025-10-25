<?php
// controllers/PaymentController.php
class PaymentController {
    private $paymentManager;
    private $school_id;
    private $user_type;

    public function __construct(PaymentManager $paymentManager, $school_id, $user_type) {
        $this->paymentManager = $paymentManager;
        $this->school_id = $school_id;
        $this->user_type = $user_type;
    }

    public function handleRequest() {
        $tab = $_GET['tab'] ?? 'view';
        $selected_class_id = $_GET['class_id'] ?? null;
        $errors = [];
        $form_data = [];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->handlePostRequest($selected_class_id, $errors, $form_data);
        }

        $classes = $this->paymentManager->getAllClasses();
        $payments = null;
        $total = 0;

        if ($selected_class_id) {
            $payments = $this->paymentManager->getPaymentsByClass($selected_class_id);
            $total = $this->paymentManager->getTotalPayments($selected_class_id);
        }

        return [
            'tab' => $tab,
            'selected_class_id' => $selected_class_id,
            'errors' => $errors,
            'form_data' => $form_data,
            'classes' => $classes,
            'payments' => $payments,
            'total' => $total,
            'message' => $_GET['msg'] ?? null
        ];
    }

    private function handlePostRequest(&$selected_class_id, &$errors, &$form_data) {
        $class_id = $_POST['class_id'] ?? 0;
        $title = trim($_POST['title'] ?? '');
        $amount = $_POST['amount'] ?? 0;
        $form_data = ['title' => $title, 'amount' => $amount];

        $errors = $this->paymentManager->validatePaymentData($title, $amount);

        if (empty($errors)) {
            if (isset($_POST['add_fee'])) {
                $this->handleAddPayment($class_id, $title, $amount);
            } elseif (isset($_POST['edit_fee'])) {
                $this->handleEditPayment($class_id, $_POST['id'], $title, $amount);
            } elseif (isset($_POST['delete_fee'])) {
                $this->handleDeletePayment($class_id, $_POST['id']);
            }
        } else {
            $selected_class_id = $class_id;
        }
    }

    private function handleAddPayment($class_id, $title, $amount) {
        if ($this->paymentManager->addPayment($class_id, $title, $amount)) {
            $this->redirect("manage_payments.php?class_id=$class_id&msg=added&tab=view");
        }
    }

    private function handleEditPayment($class_id, $id, $title, $amount) {
        if ($this->paymentManager->updatePayment($id, $title, $amount)) {
            $this->redirect("manage_payments.php?class_id=$class_id&msg=edited&tab=view");
        }
    }

    private function handleDeletePayment($class_id, $id) {
        if ($this->paymentManager->deletePayment($id)) {
            $this->redirect("manage_payments.php?class_id=$class_id&msg=deleted&tab=view");
        }
    }

    private function redirect($url) {
        header("Location: $url");
        exit;
    }
}
?>