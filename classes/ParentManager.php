<?php
// classes/ParentManager.php
require_once 'dbconnect.php';
require_once '../partials/algorithms.php';

class ParentManager {
    private $db;
    private $school_id;
    
    public function __construct(DatabaseConnection $db, int $school_id) {
        $this->db = $db;
        $this->school_id = $school_id;
    }
    
    public function getAllParents(): array {
        $stmt = $this->db->prepare("SELECT * FROM parents WHERE school_id=? ORDER BY id DESC");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }
    
    public function validateParentData(array $data, bool $isEdit = false): array {
        $errors = [];
        
        // Validate full name
        if (empty($data['full_name'])) {
            $errors['full_name'] = "Full name is required";
        } elseif (strlen($data['full_name']) > 100) {
            $errors['full_name'] = "Name must be less than 100 characters";
        } elseif (!preg_match('/^[a-zA-Z\s\.\-]+$/', $data['full_name'])) {
            $errors['full_name'] = "Only letters, spaces, dots and hyphens allowed";
        }

        // Validate contact
        if (empty($data['contact'])) {
            $errors['contact'] = "Contact number is required";
        } elseif (!preg_match('/^(97|98)[0-9]{8}$/', $data['contact'])) {
            $errors['contact'] = "Contact must start with 97 or 98 and be 10 digits total";
        }

        // Validate address
        if (empty($data['address'])) {
            $errors['address'] = "Address is required";
        } elseif (strlen($data['address']) > 255) {
            $errors['address'] = "Address must be less than 255 characters";
        } elseif (!preg_match('/^[a-zA-Z]/', $data['address'])) {
            $errors['address'] = "Address must start with a letter";
        }

        // Validate email
        if (empty($data['email'])) {
            $errors['email'] = "Email is required";
        } elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = "Invalid email format";
        } elseif (strlen($data['email']) > 100) {
            $errors['email'] = "Email must be less than 100 characters";
        }

        // Validate username
        if (empty($data['username'])) {
            $errors['username'] = "Username is required";
        } elseif (strlen($data['username']) < 4 || strlen($data['username']) > 20) {
            $errors['username'] = "Username must be 4-20 characters";
        } elseif (!preg_match('/^[a-zA-Z0-9_]+$/', $data['username'])) {
            $errors['username'] = "Only letters, numbers and underscore allowed";
        }

        // Additional validation for add action
        if (!$isEdit && empty($data['password'])) {
            $errors['password'] = "Password is required";
        } elseif (!$isEdit && strlen($data['password']) < 8) {
            $errors['password'] = "Password must be at least 8 characters";
        }

        return $errors;
    }
    
    public function addParent(array $data): bool {
        $this->db->begin_transaction();
        try {
            $password_hash = custom_password_hash($data['password']);
            
            // Insert into parents table
            $stmt1 = $this->db->prepare("INSERT INTO parents (full_name, contact, address, email, username, password, school_id) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt1->bind_param("ssssssi", $data['full_name'], $data['contact'], $data['address'], $data['email'], $data['username'], $password_hash, $this->school_id);
            
            if (!$stmt1->execute()) {
                throw new Exception("Parent insert failed: " . $stmt1->error);
            }
            
            // Insert into users table
            $stmt2 = $this->db->prepare("INSERT INTO users (username, type, password, email, school_id) VALUES (?, 'parent', ?, ?, ?)");
            $stmt2->bind_param("sssi", $data['username'], $password_hash, $data['email'], $this->school_id);
            
            if (!$stmt2->execute()) {
                throw new Exception("User insert failed: " . $stmt2->error);
            }
            
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollback();
            error_log("Database error: " . $e->getMessage());
            return false;
        }
    }
    
    public function updateParent(array $data): bool {
        $this->db->begin_transaction();
        try {
            // Update parent
            $stmt = $this->db->prepare("UPDATE parents SET full_name=?, contact=?, address=?, email=?, username=? WHERE id=? AND school_id=?");
            $stmt->bind_param("sssssii", $data['full_name'], $data['contact'], $data['address'], $data['email'], $data['username'], $data['parent_id'], $this->school_id);
            
            if (!$stmt->execute()) {
                throw new Exception("Parent update failed: " . $stmt->error);
            }
            
            // Update user
            $stmt2 = $this->db->prepare("UPDATE users SET email=?, username=? WHERE username=(SELECT username FROM parents WHERE id=? AND school_id=?) AND school_id=?");
            $stmt2->bind_param("ssiii", $data['email'], $data['username'], $data['parent_id'], $this->school_id, $this->school_id);
            
            if (!$stmt2->execute()) {
                throw new Exception("User update failed: " . $stmt2->error);
            }
            
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollback();
            error_log("Database error: " . $e->getMessage());
            return false;
        }
    }
    
    public function deleteParent(int $id): bool {
        $this->db->begin_transaction();
        try {
            $res = $this->db->prepare("SELECT username FROM parents WHERE id=? AND school_id=?");
            $res->bind_param("ii", $id, $this->school_id);
            $res->execute();
            $username = $res->get_result()->fetch_assoc()['username'] ?? '';

            if ($username) {
                $stmtDelUser = $this->db->prepare("DELETE FROM users WHERE username=? AND type='parent' AND school_id=?");
                $stmtDelUser->bind_param("si", $username, $this->school_id);
                $stmtDelUser->execute();

                $stmtDelParent = $this->db->prepare("DELETE FROM parents WHERE id=? AND school_id=?");
                $stmtDelParent->bind_param("ii", $id, $this->school_id);
                $stmtDelParent->execute();
            }
            
            $this->db->commit();
            return true;
        } catch (Exception $e) {
            $this->db->rollback();
            error_log("Database error: " . $e->getMessage());
            return false;
        }
    }
    
    public function exportToPDF(): void {
        $parents = $this->getAllParents();
        
        // Define the columns you want to export with their display names
        $columns = [
            'full_name' => 'Full Name',
            'contact' => 'Contact',
            'address' => 'Address',
            'email' => 'Email',
            'username' => 'Username'
        ];
        
        // Prepare the data for export
        $exportData = [];
        foreach ($parents as $parent) {
            $exportData[] = [
                'full_name' => $parent['full_name'] ?? '',
                'contact' => $parent['contact'] ?? '',
                'address' => $parent['address'] ?? '',
                'email' => $parent['email'] ?? '',
                'username' => $parent['username'] ?? ''
            ];
        }
        
        // Generate a dynamic title
        $title = 'Parents List - ' . date('Y-m-d');
        
        // Use the reusable PDFExporter
        PDFExporter::exportToPDF(
            $exportData,
            $columns,
            $title,
            'parents_list.pdf'
        );
    }
}