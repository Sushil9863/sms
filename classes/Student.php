<?php
class Student {
    private $db;
    private $school_id;

    public function __construct(DatabaseConnection $db, $school_id) {
        $this->db = $db;
        $this->school_id = $school_id;
    }

    public function getAllStudents($class_id_filter = null) {
        $conn = $this->db->getConnection();
        
        if ($class_id_filter) {
            $query = "SELECT s.*, p.full_name AS parent_name, c.grade AS class_grade, c.section AS class_section 
                      FROM students s
                      LEFT JOIN parents p ON s.parent_id = p.id
                      LEFT JOIN classes c ON s.class_id = c.id
                      WHERE s.school_id = ? AND s.class_id = ?
                      ORDER BY s.id DESC";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("ii", $this->school_id, $class_id_filter);
        } else {
            $query = "SELECT s.*, p.full_name AS parent_name, c.grade AS class_grade, c.section AS class_section 
                      FROM students s
                      LEFT JOIN parents p ON s.parent_id = p.id
                      LEFT JOIN classes c ON s.class_id = c.id
                      WHERE s.school_id = ?
                      ORDER BY s.id DESC";
            $stmt = $conn->prepare($query);
            $stmt->bind_param("i", $this->school_id);
        }

        $stmt->execute();
        return $stmt->get_result();
    }

    public function addStudent($data) {
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare("INSERT INTO students (full_name, gender, dob, class_id, parent_id, school_id) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->bind_param(
            "sssiii",
            $data['full_name'],
            $data['gender'],
            $data['dob'],
            $data['class_id'],
            $data['parent_id'],
            $this->school_id
        );
        return $stmt->execute();
    }

    public function updateStudent($data) {
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare("UPDATE students SET full_name=?, gender=?, dob=?, class_id=?, parent_id=? WHERE id=? AND school_id=?");
        $stmt->bind_param(
            "sssiiii",
            $data['full_name'],
            $data['gender'],
            $data['dob'],
            $data['class_id'],
            $data['parent_id'],
            $data['student_id'],
            $this->school_id
        );
        return $stmt->execute();
    }

    public function deleteStudent($student_id) {
        $conn = $this->db->getConnection();
        $stmt = $conn->prepare("DELETE FROM students WHERE id = ? AND school_id = ?");
        $stmt->bind_param("ii", $student_id, $this->school_id);
        return $stmt->execute();
    }

    public function validateStudentData($data) {
        $errors = [];

        // Validate full name
        if (empty($data['full_name'])) {
            $errors['full_name'] = "Full name is required";
        } elseif (!preg_match('/^[a-zA-Z\s\-\.]{2,100}$/', $data['full_name'])) {
            $errors['full_name'] = "Name must be 2-100 letters, spaces, hyphens or periods";
        }

        // Validate date of birth
        if (empty($data['dob'])) {
            $errors['dob'] = "Date of birth is required";
        } else {
            $dob_date = DateTime::createFromFormat('Y-m-d', $data['dob']);
            $today = new DateTime();
            $min_age = new DateTime('-3 years');
            $max_age = new DateTime('-18 years');

            if (!$dob_date) {
                $errors['dob'] = "Invalid date format";
            } elseif ($dob_date > $min_age) {
                $errors['dob'] = "Student must be at least 3 years old";
            } elseif ($dob_date < $max_age) {
                $errors['dob'] = "Student must be younger than 18 years";
            }
        }

        return $errors;
    }
}
?>