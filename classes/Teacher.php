<?php
class Teacher
{
    private $db;
    private $conn;
    private $school_id;

    public function __construct(DatabaseConnection $db, $school_id)
    {
        $this->db = $db;
        $this->school_id = $school_id;
    }

    public function getAllTeachers()
    {
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare("SELECT * FROM teachers WHERE school_id = ? ORDER BY id DESC");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function addTeacher($data)
    {
        $conn = $this->db->getConnection();

        try {
            $conn->begin_transaction();
            error_log("Starting teacher insertion transaction");

            // First insert into users table
            $user_sql = "INSERT INTO users (school_id, username, type, password, email) VALUES (?, ?, 'teacher', ?, ?)";
            $user_stmt = $conn->prepare($user_sql);

            if (!$user_stmt) {
                throw new Exception("Prepare failed for users: " . $conn->error);
            }

            $user_stmt->bind_param("isss", $this->school_id, $data['username'], $data['password'], $data['email']);

            if (!$user_stmt->execute()) {
                throw new Exception("Failed to insert into users: " . $user_stmt->error);
            }

            $user_id = $conn->insert_id;
            error_log("User inserted with ID: " . $user_id);
            $user_stmt->close();

            // Then insert into teachers table
            $teacher_sql = "INSERT INTO teachers (user_id, school_id, full_name, address, phone, email, username, password) VALUES (?, ?, ?, ?, ?, ?, ?, ?)";
            $teacher_stmt = $conn->prepare($teacher_sql);

            if (!$teacher_stmt) {
                throw new Exception("Prepare failed for teachers: " . $conn->error);
            }

            $teacher_stmt->bind_param(
                "iissssss",
                $user_id,
                $this->school_id,
                $data['full_name'],
                $data['address'],
                $data['phone'],
                $data['email'],
                $data['username'],
                $data['password']
            );

            if (!$teacher_stmt->execute()) {
                throw new Exception("Failed to insert into teachers: " . $teacher_stmt->error);
            }

            error_log("Teacher inserted successfully with ID: " . $conn->insert_id);
            $teacher_stmt->close();

            $conn->commit();
            return true;

        } catch (Exception $e) {
            $conn->rollback();
            error_log("Error adding teacher: " . $e->getMessage());
            return false;
        }
    }

    public function updateTeacher($data)
    {
        $conn = $this->db->getConnection();

        try {
            $conn->begin_transaction();
            error_log("Starting teacher update for ID: " . $data['teacher_id']);

            // 1. Update teachers table
            $stmt = $conn->prepare("UPDATE teachers SET full_name=?, address=?, phone=?, email=? WHERE id=? AND school_id=?");
            $stmt->bind_param(
                "ssssii",
                $data['full_name'],
                $data['address'],
                $data['phone'],
                $data['email'],
                $data['teacher_id'],
                $this->school_id
            );

            if (!$stmt->execute()) {
                throw new Exception("Failed to update teacher: " . $stmt->error);
            }
            error_log("Teacher basic info updated");

            // 2. Get the username to update users table
            $stmt = $conn->prepare("SELECT username FROM teachers WHERE id = ?");
            $stmt->bind_param("i", $data['teacher_id']);
            $stmt->execute();
            $result = $stmt->get_result();
            $teacher = $result->fetch_assoc();

            if (!$teacher) {
                throw new Exception("Teacher not found after update");
            }

            // 3. Update users table
            $stmt = $conn->prepare("UPDATE users SET email=? WHERE username=?");
            $stmt->bind_param("ss", $data['email'], $teacher['username']);

            if (!$stmt->execute()) {
                throw new Exception("Failed to update user: " . $stmt->error);
            }
            error_log("User email updated");

            $conn->commit();
            return true;

        } catch (Exception $e) {
            $conn->rollback();
            error_log("Error updating teacher: " . $e->getMessage());
            return false;
        }
    }

    public function deleteTeacher($id)
    {
        $conn = $this->db->getConnection();

        try {
            $conn->begin_transaction();

            // 1. Get user_id
            $stmt = $conn->prepare("SELECT user_id FROM teachers WHERE id = ? AND school_id = ?");
            $stmt->bind_param("ii", $id, $this->school_id);
            $stmt->execute();
            $result = $stmt->get_result();
            $teacher = $result->fetch_assoc();

            if (!$teacher) {
                throw new Exception("Teacher not found");
            }

            $user_id = $teacher['user_id'];

            // 2. Handle subjects first (NEW)
            $stmt = $conn->prepare("UPDATE subjects SET teacher_id = NULL WHERE teacher_id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            // 3. Remove from classes
            $stmt = $conn->prepare("UPDATE classes SET class_teacher_id = NULL WHERE class_teacher_id = ?");
            $stmt->bind_param("i", $id);
            $stmt->execute();
            $stmt->close();

            // 4. Delete from teachers
            $stmt = $conn->prepare("DELETE FROM teachers WHERE id = ? AND school_id = ?");
            $stmt->bind_param("ii", $id, $this->school_id);
            $stmt->execute();
            $stmt->close();

            // 5. Delete from users
            $stmt = $conn->prepare("DELETE FROM users WHERE id = ?");
            $stmt->bind_param("i", $user_id);
            $stmt->execute();
            $stmt->close();

            $conn->commit();
            return true;

        } catch (Exception $e) {
            $conn->rollback();
            error_log("Error deleting teacher: " . $e->getMessage());
            return false;
        }
    }

    public function validateTeacherData($data, $isEdit = false)
    {
        $errors = [];

        // Validate full name
        if (empty($data['full_name'])) {
            $errors['full_name'] = "Full name is required";
        } elseif (!preg_match('/^[a-zA-Z\s]{3,50}$/', $data['full_name'])) {
            $errors['full_name'] = "Full name must be 3-50 characters and contain only letters and spaces";
        }

        // Validate address
        if (empty($data['address'])) {
            $errors['address'] = "Address is required";
        } elseif (strlen($data['address']) < 5 || strlen($data['address']) > 100) {
            $errors['address'] = "Address must be 5-100 characters";
        }

        // Validate phone
        if (empty($data['phone'])) {
            $errors['phone'] = "Phone is required";
        } elseif (!preg_match('/^[\d\s\-+]{10,15}$/', $data['phone'])) {
            $errors['phone'] = "Phone must be 10-15 digits and valid";
        }

        // Validate email
        if (empty($data['email'])) {
            $errors['email'] = "Email is required";
        } elseif (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
            $errors['email'] = "Please enter a valid email address";
        }

        // Only validate username/password for add operation
        if (!$isEdit) {
            // Validate username
            if (empty($data['username'])) {
                $errors['username'] = "Username is required";
            } elseif (!preg_match('/^[a-zA-Z0-9_]{4,20}$/', $data['username'])) {
                $errors['username'] = "Username must be 4-20 characters (letters, numbers, _)";
            }

            // Validate password
            if (empty($data['password'])) {
                $errors['password'] = "Password is required";
            } elseif (!preg_match('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[\W_]).{8,20}$/', $data['password'])) {
    $errors['password'] = "Password must be 8-20 characters with at least one uppercase, one lowercase, one number, and one special character (@$!%*?&)";
            }
        }
        return $errors;
    }
}
?>