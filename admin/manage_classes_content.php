<?php
include '../partials/dbconnect.php';
include 'check_admin.php';

class ClassManager {
    private $conn;
    private $school_id;
    private $assigned_teachers = [];
    private $existingClassPairs = [];

    public function __construct($conn, $school_id) {
        $this->conn = $conn;
        $this->school_id = $school_id;
        $this->loadAssignedTeachers();
        $this->loadExistingClassPairs();
    }

    private function loadAssignedTeachers() {
        $res = $this->conn->query("SELECT class_teacher_id FROM classes WHERE class_teacher_id IS NOT NULL");
        while ($row = $res->fetch_assoc()) {
            $this->assigned_teachers[] = $row['class_teacher_id'];
        }
    }

    private function loadExistingClassPairs() {
        $result = $this->conn->query("SELECT grade, section FROM classes WHERE school_id = $this->school_id");
        while ($row = $result->fetch_assoc()) {
            $this->existingClassPairs[] = ['grade' => strtolower($row['grade']), 'section' => strtolower($row['section'])];
        }
    }

    public function getTeachers() {
        $stmt = $this->conn->prepare("SELECT id, username, full_name FROM teachers WHERE school_id = ? ORDER BY full_name ASC");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function getClasses() {
        $stmt = $this->conn->prepare("SELECT * FROM classes WHERE school_id = ? ORDER BY grade ASC, section ASC");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function getClassData($class_id) {
        $stmt = $this->conn->prepare("SELECT * FROM classes WHERE id = ? AND school_id = ?");
        $stmt->bind_param("ii", $class_id, $this->school_id);
        $stmt->execute();
        return $stmt->get_result()->fetch_assoc();
    }

    public function getStudents($class_id) {
        $stmt = $this->conn->prepare("SELECT st.*, p.full_name as parent_name 
                                    FROM students st 
                                    LEFT JOIN parents p ON st.parent_id = p.id 
                                    WHERE st.class_id = ?");
        $stmt->bind_param("i", $class_id);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function getSubjects($class_id) {
        $stmt = $this->conn->prepare("SELECT s.*, t.full_name as teacher_name FROM subjects s JOIN teachers t ON s.teacher_id = t.id WHERE s.class_id = ?");
        $stmt->bind_param("i", $class_id);
        $stmt->execute();
        return $stmt->get_result();
    }

    public function editSection($class_id, $new_section_name) {
        $errors = $this->validateSection($new_section_name, $class_id);
        
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        $this->conn->begin_transaction();
        try {
            $stmt = $this->conn->prepare("UPDATE classes SET section = ? WHERE id = ?");
            $stmt->bind_param("si", $new_section_name, $class_id);
            $stmt->execute();

            $stmt = $this->conn->prepare("UPDATE sections SET section_name = ? WHERE class_id = ?");
            $stmt->bind_param("si", $new_section_name, $class_id);
            $stmt->execute();

            $this->conn->commit();
            return ['success' => true];
        } catch (Exception $e) {
            $this->conn->rollback();
            return ['success' => false, 'errors' => ["Database error: " . $e->getMessage()]];
        }
    }

    public function changeClassTeacher($class_id, $new_teacher_id) {
        $errors = $this->validateTeacherChange($class_id, $new_teacher_id);
        
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        $stmt = $this->conn->prepare("UPDATE classes SET class_teacher_id = ? WHERE id = ?");
        $stmt->bind_param("ii", $new_teacher_id, $class_id);
        $stmt->execute();

        return ['success' => true];
    }

    public function addSubject($class_id, $subject_name, $teacher_id) {
        $errors = $this->validateSubject($class_id, $subject_name, $teacher_id);
        
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        $stmt = $this->conn->prepare("INSERT INTO subjects (school_id, name, class_id, teacher_id) VALUES (?, ?, ?, ?)");
        $stmt->bind_param("isii", $this->school_id, $subject_name, $class_id, $teacher_id);
        $stmt->execute();

        return ['success' => true];
    }

    public function editSubject($subject_id, $subject_name, $teacher_id) {
        $errors = $this->validateSubjectEdit($subject_id, $subject_name, $teacher_id);
        
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        $stmt = $this->conn->prepare("UPDATE subjects SET name = ?, teacher_id = ? WHERE id = ?");
        $stmt->bind_param("sii", $subject_name, $teacher_id, $subject_id);
        $stmt->execute();

        return ['success' => true];
    }

    public function deleteSubject($subject_id) {
        // Check subject belongs to this school
        $stmtCheck = $this->conn->prepare("SELECT s.id FROM subjects s JOIN classes c ON s.class_id = c.id WHERE s.id = ? AND c.school_id = ?");
        $stmtCheck->bind_param("ii", $subject_id, $this->school_id);
        $stmtCheck->execute();
        
        if ($stmtCheck->get_result()->num_rows === 0) {
            return ['success' => false, 'errors' => ["Unauthorized action."]];
        }

        $stmt = $this->conn->prepare("DELETE FROM subjects WHERE id = ?");
        $stmt->bind_param("i", $subject_id);
        $stmt->execute();

        return ['success' => true];
    }

    public function addClass($grade, $section, $class_type, $teacher_id) {
        $errors = $this->validateClass($grade, $section, $class_type, $teacher_id);
        
        if (!empty($errors)) {
            return ['success' => false, 'errors' => $errors];
        }

        $this->conn->begin_transaction();
        try {
            $stmt = $this->conn->prepare("INSERT INTO classes (grade, section, type, class_teacher_id, school_id) VALUES (?, ?, ?, ?, ?)");
            $stmt->bind_param("sssii", $grade, $section, $class_type, $teacher_id, $this->school_id);
            $stmt->execute();

            $class_id = $this->conn->insert_id;

            $stmt = $this->conn->prepare("INSERT INTO sections (class_id, section_name, school_id) VALUES (?, ?, ?)");
            $stmt->bind_param("isi", $class_id, $section, $this->school_id);
            $stmt->execute();

            $this->conn->commit();
            return ['success' => true, 'class_id' => $class_id];
        } catch (Exception $e) {
            $this->conn->rollback();
            return ['success' => false, 'errors' => ["Database error: " . $e->getMessage()]];
        }
    }

    public function deleteClass($class_id) {
        // Verify class belongs to this school
        $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE id = ? AND school_id = ?");
        $stmtCheck->bind_param("ii", $class_id, $this->school_id);
        $stmtCheck->execute();
        
        if ($stmtCheck->get_result()->num_rows === 0) {
            return ['success' => false, 'errors' => ["Unauthorized class delete."]];
        }

        // Start transaction
        $this->conn->begin_transaction();

        try {
            // Delete related students
            $stmt = $this->conn->prepare("DELETE FROM students WHERE class_id = ?");
            $stmt->bind_param("i", $class_id);
            $stmt->execute();

            // Delete related subjects
            $stmt = $this->conn->prepare("DELETE FROM subjects WHERE class_id = ?");
            $stmt->bind_param("i", $class_id);
            $stmt->execute();

            // Delete related sections
            $stmt = $this->conn->prepare("DELETE FROM sections WHERE class_id = ?");
            $stmt->bind_param("i", $class_id);
            $stmt->execute();

            // Delete related payments
            $stmt = $this->conn->prepare("DELETE FROM payments WHERE class_id = ?");
            $stmt->bind_param("i", $class_id);
            $stmt->execute();

            // Delete the class itself
            $stmt = $this->conn->prepare("DELETE FROM classes WHERE id = ?");
            $stmt->bind_param("i", $class_id);
            $stmt->execute();

            $this->conn->commit();
            return ['success' => true];
        } catch (Exception $e) {
            $this->conn->rollback();
            return ['success' => false, 'errors' => ["Failed to delete class: " . $e->getMessage()]];
        }
    }

    private function validateSection($section_name, $class_id = null) {
        $errors = [];
        
        if (empty($section_name)) {
            $errors[] = "Section name cannot be empty.";
        } elseif (!preg_match('/^[a-zA-Z0-9 ]+$/', $section_name)) {
            $errors[] = "Section name can only contain letters, numbers and spaces.";
        } elseif (strlen($section_name) > 10) {
            $errors[] = "Section name cannot exceed 10 characters.";
        }
        
        if ($class_id) {
            // Get grade for this class
            $stmtCheck = $this->conn->prepare("SELECT grade FROM classes WHERE id = ? AND school_id = ?");
            $stmtCheck->bind_param("ii", $class_id, $this->school_id);
            $stmtCheck->execute();
            $classData = $stmtCheck->get_result()->fetch_assoc();
            $grade = $classData['grade'];
            
            // Check if section already exists for this grade
            $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE grade = ? AND section = ? AND school_id = ? AND id != ?");
            $stmtCheck->bind_param("ssii", $grade, $section_name, $this->school_id, $class_id);
            $stmtCheck->execute();
            if ($stmtCheck->get_result()->num_rows > 0) {
                $errors[] = "This section already exists for grade $grade.";
            }
        }
        
        return $errors;
    }

    private function validateTeacherChange($class_id, $new_teacher_id) {
        $errors = [];
        
        if (empty($new_teacher_id)) {
            $errors[] = "Please select a teacher.";
        }

        // Check that the class belongs to the current school
        $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE id = ? AND school_id = ?");
        $stmtCheck->bind_param("ii", $class_id, $this->school_id);
        $stmtCheck->execute();
        if ($stmtCheck->get_result()->num_rows === 0) {
            $errors[] = "Unauthorized teacher change.";
        }

        // Check that the teacher belongs to the current school
        $stmt = $this->conn->prepare("SELECT id FROM teachers WHERE id = ? AND school_id = ?");
        $stmt->bind_param("ii", $new_teacher_id, $this->school_id);
        $stmt->execute();
        if ($stmt->get_result()->num_rows === 0) {
            $errors[] = "Invalid teacher selected.";
        }

        // Check if teacher is already assigned as class teacher to another class
        $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE class_teacher_id = ? AND id != ? AND school_id = ?");
        $stmtCheck->bind_param("iii", $new_teacher_id, $class_id, $this->school_id);
        $stmtCheck->execute();
        if ($stmtCheck->get_result()->num_rows > 0) {
            $errors[] = "This teacher is already assigned as class teacher to another class.";
        }

        return $errors;
    }

    private function validateSubject($class_id, $subject_name, $teacher_id) {
        $errors = [];
        
        if (empty($subject_name)) {
            $errors[] = "Subject name cannot be empty.";
        } elseif (!preg_match('/^[a-zA-Z0-9 ]+$/', $subject_name)) {
            $errors[] = "Subject name can only contain letters, numbers and spaces.";
        } elseif (strlen($subject_name) > 50) {
            $errors[] = "Subject name cannot exceed 50 characters.";
        }
        
        if (empty($teacher_id)) {
            $errors[] = "Please select a teacher.";
        }

        // Check class belongs to school
        $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE id = ? AND school_id = ?");
        $stmtCheck->bind_param("ii", $class_id, $this->school_id);
        $stmtCheck->execute();
        if ($stmtCheck->get_result()->num_rows === 0) {
            $errors[] = "Unauthorized action.";
        }

        // Check teacher belongs to school
        $stmtCheck2 = $this->conn->prepare("SELECT id FROM teachers WHERE id = ? AND school_id = ?");
        $stmtCheck2->bind_param("ii", $teacher_id, $this->school_id);
        $stmtCheck2->execute();
        if ($stmtCheck2->get_result()->num_rows === 0) {
            $errors[] = "Invalid teacher selected.";
        }
        
        // Check if subject already exists for this class
        $stmtCheck = $this->conn->prepare("SELECT id FROM subjects WHERE class_id = ? AND name = ?");
        $stmtCheck->bind_param("is", $class_id, $subject_name);
        $stmtCheck->execute();
        if ($stmtCheck->get_result()->num_rows > 0) {
            $errors[] = "This subject already exists for this class.";
        }

        return $errors;
    }

    private function validateSubjectEdit($subject_id, $subject_name, $teacher_id) {
        $errors = [];
        
        if (empty($subject_name)) {
            $errors[] = "Subject name cannot be empty.";
        } elseif (!preg_match('/^[a-zA-Z0-9 ]+$/', $subject_name)) {
            $errors[] = "Subject name can only contain letters, numbers and spaces.";
        } elseif (strlen($subject_name) > 50) {
            $errors[] = "Subject name cannot exceed 50 characters.";
        }
        
        if (empty($teacher_id)) {
            $errors[] = "Please select a teacher.";
        }

        // Check subject belongs to this school via class
        $stmtCheck = $this->conn->prepare("SELECT s.id, s.class_id FROM subjects s JOIN classes c ON s.class_id = c.id WHERE s.id = ? AND c.school_id = ?");
        $stmtCheck->bind_param("ii", $subject_id, $this->school_id);
        $stmtCheck->execute();
        $subjectResult = $stmtCheck->get_result();
        
        if ($subjectResult->num_rows === 0) {
            $errors[] = "Unauthorized action.";
        } else {
            $subjectData = $subjectResult->fetch_assoc();
            $class_id = $subjectData['class_id'];
            
            // Check if subject name already exists for this class (excluding current subject)
            $stmtCheck = $this->conn->prepare("SELECT id FROM subjects WHERE class_id = ? AND name = ? AND id != ?");
            $stmtCheck->bind_param("isi", $class_id, $subject_name, $subject_id);
            $stmtCheck->execute();
            if ($stmtCheck->get_result()->num_rows > 0) {
                $errors[] = "This subject already exists for this class.";
            }
        }

        // Check teacher belongs to school
        $stmtCheck2 = $this->conn->prepare("SELECT id FROM teachers WHERE id = ? AND school_id = ?");
        $stmtCheck2->bind_param("ii", $teacher_id, $this->school_id);
        $stmtCheck2->execute();
        if ($stmtCheck2->get_result()->num_rows === 0) {
            $errors[] = "Invalid teacher selected.";
        }

        return $errors;
    }

    private function validateClass($grade, $section, $class_type, $teacher_id) {
        $errors = [];
        
        // Validate grade
        $validGrades = ['nursery', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11', '12'];
        if (empty($grade)) {
            $errors[] = "Grade cannot be empty.";
        } elseif (!in_array(strtolower($grade), $validGrades)) {
            $errors[] = "Grade must be between Nursery and 12.";
        }
        
        // Validate section
        if (empty($section)) {
            $errors[] = "Section cannot be empty.";
        } elseif (!preg_match('/^[a-zA-Z0-9]+$/', $section)) {
            $errors[] = "Section can only contain letters and numbers.";
        }
        
        // Validate class type
        $validTypes = ['pre-primary', 'primary', 'secondary'];
        if (empty($class_type) || !in_array($class_type, $validTypes)) {
            $errors[] = "Invalid class type selected.";
        }
        
        // Validate teacher
        if (empty($teacher_id)) {
            $errors[] = "Please select a class teacher.";
        }

        // Verify teacher belongs to school
        $stmtCheck = $this->conn->prepare("SELECT full_name FROM teachers WHERE id = ? AND school_id = ?");
        $stmtCheck->bind_param("ii", $teacher_id, $this->school_id);
        $stmtCheck->execute();
        $result = $stmtCheck->get_result();
        if ($result->num_rows === 0) {
            $errors[] = "Invalid class teacher selected.";
        } else {
            // Check if teacher is already assigned to another class
            $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE class_teacher_id = ? AND school_id = ?");
            $stmtCheck->bind_param("ii", $teacher_id, $this->school_id);
            $stmtCheck->execute();
            if ($stmtCheck->get_result()->num_rows > 0) {
                $errors[] = "This teacher is already assigned as class teacher to another class.";
            }
        }
        
        // Check if class already exists
        $stmtCheck = $this->conn->prepare("SELECT id FROM classes WHERE grade = ? AND section = ? AND school_id = ?");
        $stmtCheck->bind_param("ssi", $grade, $section, $this->school_id);
        $stmtCheck->execute();
        if ($stmtCheck->get_result()->num_rows > 0) {
            $errors[] = "A class with this grade and section already exists.";
        }

        return $errors;
    }

    public function isTeacherAssigned($teacher_id) {
        return in_array($teacher_id, $this->assigned_teachers);
    }
}

// Initialize session and check admin
$school_id = $_SESSION['school_id'] ?? null;
if (!$school_id) {
    die("Access denied. School not identified.");
}

// Initialize ClassManager
$classManager = new ClassManager($conn, $school_id);

// Handle form submissions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (isset($_POST['edit_section'])) {
        $result = $classManager->editSection($_POST['class_id'], trim($_POST['section_name']));
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . urlencode($_POST['class_id']) . "&success=Section updated successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . urlencode($_POST['class_id']) . "&error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
    
    if (isset($_POST['change_teacher'])) {
        $result = $classManager->changeClassTeacher($_POST['class_id'], $_POST['teacher_id']);
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . urlencode($_POST['class_id']) . "&success=Class teacher updated successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . urlencode($_POST['class_id']) . "&error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
    
    if (isset($_POST['add_subject'])) {
        $result = $classManager->addSubject($_POST['class_id'], trim($_POST['subject_name']), $_POST['teacher_id']);
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_POST['class_id'] . "&success=Subject added successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_POST['class_id'] . "&error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
    
    if (isset($_POST['edit_subject'])) {
        $result = $classManager->editSubject($_POST['subject_id'], trim($_POST['subject_name']), $_POST['teacher_id']);
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_GET['class_id'] . "&success=Subject updated successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_GET['class_id'] . "&error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
    
    if (isset($_POST['delete_subject'])) {
        $result = $classManager->deleteSubject($_POST['subject_id']);
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_GET['class_id'] . "&success=Subject deleted successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_GET['class_id'] . "&error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
    
    if (isset($_POST['add_class'])) {
        $result = $classManager->addClass(trim($_POST['grade']), trim($_POST['section']), $_POST['class_type'], $_POST['class_teacher_id']);
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $result['class_id'] . "&success=Class added successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
    
    if (isset($_POST['delete_class'])) {
        $result = $classManager->deleteClass($_POST['class_id']);
        if ($result['success']) {
            header("Location: " . $_SERVER['PHP_SELF'] . "?success=Class deleted successfully");
        } else {
            header("Location: " . $_SERVER['PHP_SELF'] . "?class_id=" . $_POST['class_id'] . "&error=" . urlencode(implode("<br>", $result['errors'])));
        }
        exit;
    }
}

// Get data for display
$teacher_result = $classManager->getTeachers();
$class_result = $classManager->getClasses();
$selected_class_id = $_GET['class_id'] ?? null;

$students = $subjects = $class_data = null;
if ($selected_class_id) {
    $class_data = $classManager->getClassData($selected_class_id);
    if (!$class_data) {
        die("Unauthorized class access.");
    }
    $students = $classManager->getStudents($selected_class_id);
    $subjects = $classManager->getSubjects($selected_class_id);
}
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8" />
  <title>Manage Classes</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <style>
    .glass {
      background: rgba(255, 255, 255, 0.7);
      backdrop-filter: blur(10px);
      -webkit-backdrop-filter: blur(10px);
    }

    .modal-glow-blue {
      transition: all 0.3s ease;
      box-shadow: 0 0 15px rgba(59, 130, 246, 0);
    }

    .modal-glow-blue:hover {
      box-shadow: 0 0 25px rgba(59, 130, 246, 0.8);
    }

    .modal-glow-green {
      transition: all 0.3s ease;
      box-shadow: 0 0 15px rgba(34, 197, 94, 0);
    }

    .modal-glow-green:hover {
      box-shadow: 0 0 25px rgba(34, 197, 94, 0.8);
    }

    .modal-glow-red {
      transition: all 0.3s ease;
      box-shadow: 0 0 15px rgba(239, 68, 68, 0);
    }

    .modal-glow-red:hover {
      box-shadow: 0 0 25px rgba(239, 68, 68, 0.8);
    }

    .search-container {
      position: relative;
      width: 100%;
      max-width: 400px;
    }

    .search-input {
      padding-left: 40px;
      border-radius: 8px;
      border: 1px solid #d1d5db;
      transition: all 0.3s ease;
      height: 42px;
    }

    .search-input:focus {
      outline: none;
      border-color: #3b82f6;
      box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.2);
    }

    .search-icon {
      position: absolute;
      left: 12px;
      top: 50%;
      transform: translateY(-50%);
      color: #9ca3af;
    }

    .modal-transparent {
      background: rgba(255, 255, 255, 0.85);
      backdrop-filter: blur(12px);
      -webkit-backdrop-filter: blur(12px);
      border: 1px solid rgba(255, 255, 255, 0.2);
    }
    
    .toast {
      position: fixed;
      top: 20px;
      right: 20px;
      padding: 15px 20px;
      border-radius: 8px;
      color: white;
      z-index: 1000;
      opacity: 0;
      transition: opacity 0.5s ease-in-out;
      max-width: 400px;
    }
    
    .toast-success {
      background-color: #10B981;
    }
    
    .toast-error {
      background-color: #EF4444;
    }
    
    .toast-show {
      opacity: 1;
    }
  </style>
</head>

<body class="bg-gray-100 p-6">
  <!-- Toast Notification -->
  <?php if (isset($_GET['success'])): ?>
    <div id="toast" class="toast toast-success">
      <?= htmlspecialchars($_GET['success']) ?>
    </div>
  <?php endif; ?>
  
  <?php if (isset($_GET['error'])): ?>
    <div id="toast" class="toast toast-error">
      <?= htmlspecialchars($_GET['error']) ?>
    </div>
  <?php endif; ?>

  <div class="max-w-7xl mx-auto bg-white p-6 rounded-lg shadow space-y-8">
    <div class="flex justify-between items-center">
      <h1 class="text-3xl font-bold text-gray-800">📘 Manage Classes</h1>
      <div>
        <button onclick="document.getElementById('addModal').classList.remove('hidden')"
          class="bg-blue-600 hover:bg-blue-700 text-white px-5 py-2 rounded-lg">+ Add Class</button>
        <?php if ($selected_class_id): ?>
          <button onclick="document.getElementById('deleteClassModal').classList.remove('hidden')"
            class="ml-4 bg-red-600 hover:bg-red-700 text-white px-4 py-2 rounded">Delete Class</button>
        <?php endif; ?>
      </div>
    </div>

    <div class="flex items-center space-x-4">
      <!-- Class dropdown -->
      <select id="classSelect"
        class="border px-4 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500 transition">
        <option value="">-- Select a Class --</option>
        <?php while ($class = $class_result->fetch_assoc()): ?>
          <option value="<?= $class['id'] ?>" <?= ($selected_class_id == $class['id']) ? 'selected' : '' ?>>
            Grade <?= htmlspecialchars($class['grade']) ?> - <?= htmlspecialchars($class['section']) ?>
          </option>
        <?php endwhile; ?>
      </select>
    </div>

    <!-- Tabs -->
    <div class="border-b border-gray-200 mt-6">
      <nav class="-mb-px flex space-x-8" id="tabs">
        <button class="tab-btn border-b-2 border-blue-600 text-blue-600 font-semibold py-2 px-4 cursor-pointer"
          data-tab="students" onclick="openTab('students')">Students</button>
        <button class="tab-btn border-b-2 border-transparent text-gray-500 py-2 px-4 cursor-pointer" data-tab="subjects"
          onclick="openTab('subjects')">Subjects</button>
        <button class="tab-btn border-b-2 border-transparent text-gray-500 py-2 px-4 cursor-pointer" data-tab="teacher"
          onclick="openTab('teacher')">Class Teacher</button>
        <button class="tab-btn border-b-2 border-transparent text-gray-500 py-2 px-4 cursor-pointer" data-tab="sections"
          onclick="openTab('sections')">Sections</button>
      </nav>
    </div>

    <!-- Tab Contents -->
    <div id="students" class="tab-content mt-6">
      <?php if ($students && $students->num_rows > 0): ?>
        <table class="w-full border border-gray-300 rounded-md">
          <thead class="bg-gray-200">
            <tr>
              <th class="p-3 border border-gray-300">Full Name</th>
              <th class="p-3 border border-gray-300">Gender</th>
              <th class="p-3 border border-gray-300">DOB</th>
              <th class="p-3 border border-gray-300">Parent</th>
            </tr>
          </thead>
          <tbody>
            <?php while ($student = $students->fetch_assoc()): ?>
              <tr>
                <td class="border p-2"><?= htmlspecialchars($student['full_name']) ?></td>
                <td class="border p-2"><?= htmlspecialchars($student['gender']) ?></td>
                <td class="border p-2"><?= htmlspecialchars($student['dob']) ?></td>
                <td class="border p-2"><?= htmlspecialchars($student['parent_name'] ?? 'N/A') ?></td>
              </tr>
            <?php endwhile; ?>
          </tbody>
        </table>
      <?php else: ?>
        <p class="text-gray-500">No students found for this class.</p>
      <?php endif; ?>
    </div>

    <div id="subjects" class="tab-content mt-6 hidden">
      <button onclick="document.getElementById('addSubjectModal').classList.remove('hidden')"
        class="mb-4 bg-green-600 hover:bg-green-700 text-white px-4 py-2 rounded">+ Add Subject</button>
      <?php if ($subjects && $subjects->num_rows > 0): ?>
        <table class="w-full border border-gray-300 rounded-md">
          <thead class="bg-gray-200">
            <tr>
              <th class="p-3 border border-gray-300">Subject Name</th>
              <th class="p-3 border border-gray-300">Teacher</th>
              <th class="p-3 border border-gray-300">Actions</th>
            </tr>
          </thead>
          <tbody>
            <?php while ($subject = $subjects->fetch_assoc()): ?>
              <tr>
                <td class="border p-2"><?= htmlspecialchars($subject['name']) ?></td>
                <td class="border p-2"><?= htmlspecialchars($subject['teacher_name']) ?></td>
                <td class="border p-2 space-x-2">
                  <button
                    onclick="openEditSubjectModal(<?= $subject['id'] ?>, '<?= addslashes(htmlspecialchars($subject['name'])) ?>', <?= $subject['teacher_id'] ?>)"
                    class="text-blue-600 hover:underline">Edit</button>
                  <form method="post" class="inline" onsubmit="return confirm('Delete this subject?');">
                    <input type="hidden" name="subject_id" value="<?= $subject['id'] ?>">
                    <button type="submit" name="delete_subject" class="text-red-600 hover:underline">Delete</button>
                  </form>
                </td>
              </tr>
            <?php endwhile; ?>
          </tbody>
        </table>
      <?php else: ?>
        <p class="text-gray-500">No subjects found for this class.</p>
      <?php endif; ?>
    </div>

    <div id="teacher" class="tab-content mt-6 hidden">
      <?php if ($selected_class_id): ?>
        <?php
        $teacher_id = $class_data['class_teacher_id'] ?? null;
        $teacher_name = 'Not assigned';

        if ($teacher_id) {
          $stmt = $conn->prepare("SELECT full_name FROM teachers WHERE id = ?");
          $stmt->bind_param("i", $teacher_id);
          $stmt->execute();
          $result = $stmt->get_result();
          if ($row = $result->fetch_assoc()) {
            $teacher_name = htmlspecialchars($row['full_name']);
          }
          $stmt->close();
        }
        ?>

        <p><strong>Current Class Teacher:</strong> <?= $teacher_name ?></p>
        <button onclick="document.getElementById('changeTeacherModal').classList.remove('hidden')"
          class="mt-4 bg-yellow-500 hover:bg-yellow-600 text-white px-4 py-2 rounded">Change Class Teacher</button>
      <?php else: ?>
        <p class="text-gray-500">Select a class first.</p>
      <?php endif; ?>
    </div>

    <div id="sections" class="tab-content mt-6 hidden">
      <?php if ($selected_class_id): ?>
        <p><strong>Current Section:</strong> <?= htmlspecialchars($class_data['section']) ?></p>
        <button onclick="document.getElementById('editSectionModal').classList.remove('hidden')"
                    class="mt-4 bg-purple-600 hover:bg-purple-700 text-white px-4 py-2 rounded">Edit Section</button>
      <?php else: ?>
        <p class="text-gray-500">Select a class first.</p>
      <?php endif; ?>
    </div>
  </div>

  <!-- Add Class Modal -->
  <div id="addModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
    <div class="modal-transparent rounded-lg p-6 w-full max-w-md modal-glow-blue">
      <div class="flex justify-between items-center mb-4">
        <h3 class="text-xl font-bold text-gray-800">Add New Class</h3>
        <button onclick="document.getElementById('addModal').classList.add('hidden')" class="text-gray-500 hover:text-gray-700">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
      <form method="post" action="">
        <div class="space-y-4">
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Grade</label>
            <select name="grade" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
              <option value="">-- Select Grade --</option>
              <option value="nursery">Nursery</option>
              <?php for ($i = 1; $i <= 12; $i++): ?>
                <option value="<?= $i ?>">Grade <?= $i ?></option>
              <?php endfor; ?>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Section</label>
            <input type="text" name="section" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500" placeholder="A, B, C, etc.">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Class Type</label>
            <select name="class_type" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
              <option value="pre-primary">Pre-Primary</option>
              <option value="primary">Primary</option>
              <option value="secondary">Secondary</option>
            </select>
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Class Teacher</label>
            <select name="class_teacher_id" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
              <option value="">-- Select Teacher --</option>
              <?php while ($teacher = $teacher_result->fetch_assoc()): ?>
                <?php if (!$classManager->isTeacherAssigned($teacher['id'])): ?>
                  <option value="<?= $teacher['id'] ?>"><?= htmlspecialchars($teacher['full_name']) ?></option>
                <?php endif; ?>
              <?php endwhile; ?>
            </select>
          </div>
        </div>
        <div class="mt-6 flex justify-end space-x-3">
          <button type="button" onclick="document.getElementById('addModal').classList.add('hidden')" class="px-4 py-2 border rounded-lg hover:bg-gray-100">Cancel</button>
          <button type="submit" name="add_class" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700">Add Class</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Delete Class Modal -->
  <div id="deleteClassModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
    <div class="modal-transparent rounded-lg p-6 w-full max-w-md modal-glow-red">
      <div class="flex justify-between items-center mb-4">
        <h3 class="text-xl font-bold text-gray-800">Delete Class</h3>
        <button onclick="document.getElementById('deleteClassModal').classList.add('hidden')" class="text-gray-500 hover:text-gray-700">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
      <p class="mb-4 text-gray-700">Are you sure you want to delete this class? This will also delete all associated students, subjects, and records.</p>
      <form method="post" action="">
        <input type="hidden" name="class_id" value="<?= $selected_class_id ?>">
        <div class="mt-6 flex justify-end space-x-3">
          <button type="button" onclick="document.getElementById('deleteClassModal').classList.add('hidden')" class="px-4 py-2 border rounded-lg hover:bg-gray-100">Cancel</button>
          <button type="submit" name="delete_class" class="px-4 py-2 bg-red-600 text-white rounded-lg hover:bg-red-700">Delete Class</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit Section Modal -->
  <div id="editSectionModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
    <div class="modal-transparent rounded-lg p-6 w-full max-w-md modal-glow-blue">
      <div class="flex justify-between items-center mb-4">
        <h3 class="text-xl font-bold text-gray-800">Edit Section</h3>
        <button onclick="document.getElementById('editSectionModal').classList.add('hidden')" class="text-gray-500 hover:text-gray-700">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
      <form method="post" action="">
        <input type="hidden" name="class_id" value="<?= $selected_class_id ?>">
        <div class="mb-4">
          <label class="block text-sm font-medium text-gray-700 mb-1">New Section Name</label>
          <input type="text" name="section_name" value="<?= $class_data['section'] ?? '' ?>" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
        </div>
        <div class="mt-6 flex justify-end space-x-3">
          <button type="button" onclick="document.getElementById('editSectionModal').classList.add('hidden')" class="px-4 py-2 border rounded-lg hover:bg-gray-100">Cancel</button>
          <button type="submit" name="edit_section" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700">Update Section</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Change Teacher Modal -->
  <div id="changeTeacherModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
    <div class="modal-transparent rounded-lg p-6 w-full max-w-md modal-glow-blue">
      <div class="flex justify-between items-center mb-4">
        <h3 class="text-xl font-bold text-gray-800">Change Class Teacher</h3>
        <button onclick="document.getElementById('changeTeacherModal').classList.add('hidden')" class="text-gray-500 hover:text-gray-700">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
      <form method="post" action="">
        <input type="hidden" name="class_id" value="<?= $selected_class_id ?>">
        <div class="mb-4">
          <label class="block text-sm font-medium text-gray-700 mb-1">Select New Teacher</label>
          <select name="teacher_id" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
            <option value="">-- Select Teacher --</option>
            <?php 
            $teacher_result = $classManager->getTeachers();
            while ($teacher = $teacher_result->fetch_assoc()): 
              $isAssigned = $classManager->isTeacherAssigned($teacher['id']);
              $isCurrent = ($class_data['class_teacher_id'] ?? null) == $teacher['id'];
            ?>
              <option value="<?= $teacher['id'] ?>" <?= $isCurrent ? 'selected' : '' ?> <?= ($isAssigned && !$isCurrent) ? 'disabled' : '' ?>>
                <?= htmlspecialchars($teacher['full_name']) ?>
                <?= ($isAssigned && !$isCurrent) ? '(Already assigned)' : '' ?>
              </option>
            <?php endwhile; ?>
          </select>
        </div>
        <div class="mt-6 flex justify-end space-x-3">
          <button type="button" onclick="document.getElementById('changeTeacherModal').classList.add('hidden')" class="px-4 py-2 border rounded-lg hover:bg-gray-100">Cancel</button>
          <button type="submit" name="change_teacher" class="px-4 py-2 bg-blue-600 text-white rounded-lg hover:bg-blue-700">Change Teacher</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Add Subject Modal -->
  <div id="addSubjectModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
    <div class="modal-transparent rounded-lg p-6 w-full max-w-md modal-glow-green">
      <div class="flex justify-between items-center mb-4">
        <h3 class="text-xl font-bold text-gray-800">Add New Subject</h3>
        <button onclick="document.getElementById('addSubjectModal').classList.add('hidden')" class="text-gray-500 hover:text-gray-700">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
      <form method="post" action="">
        <input type="hidden" name="class_id" value="<?= $selected_class_id ?>">
        <div class="space-y-4">
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Subject Name</label>
            <input type="text" name="subject_name" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500" placeholder="e.g. Mathematics">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Teacher</label>
            <select name="teacher_id" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
              <option value="">-- Select Teacher --</option>
              <?php 
              $teacher_result = $classManager->getTeachers();
              while ($teacher = $teacher_result->fetch_assoc()): ?>
                <option value="<?= $teacher['id'] ?>"><?= htmlspecialchars($teacher['full_name']) ?></option>
              <?php endwhile; ?>
            </select>
          </div>
        </div>
        <div class="mt-6 flex justify-end space-x-3">
          <button type="button" onclick="document.getElementById('addSubjectModal').classList.add('hidden')" class="px-4 py-2 border rounded-lg hover:bg-gray-100">Cancel</button>
          <button type="submit" name="add_subject" class="px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700">Add Subject</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit Subject Modal -->
  <div id="editSubjectModal" class="fixed inset-0 bg-black bg-opacity-50 flex items-center justify-center hidden z-50">
    <div class="modal-transparent rounded-lg p-6 w-full max-w-md modal-glow-green">
      <div class="flex justify-between items-center mb-4">
        <h3 class="text-xl font-bold text-gray-800">Edit Subject</h3>
        <button onclick="document.getElementById('editSubjectModal').classList.add('hidden')" class="text-gray-500 hover:text-gray-700">
          <svg xmlns="http://www.w3.org/2000/svg" class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
          </svg>
        </button>
      </div>
      <form method="post" action="">
        <input type="hidden" name="subject_id" id="editSubjectId" value="">
        <div class="space-y-4">
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Subject Name</label>
            <input type="text" name="subject_name" id="editSubjectName" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
          </div>
          <div>
            <label class="block text-sm font-medium text-gray-700 mb-1">Teacher</label>
            <select name="teacher_id" id="editSubjectTeacher" class="w-full border px-3 py-2 rounded-lg focus:ring-2 focus:ring-blue-500 focus:border-blue-500">
              <option value="">-- Select Teacher --</option>
              <?php 
              $teacher_result = $classManager->getTeachers();
              while ($teacher = $teacher_result->fetch_assoc()): ?>
                <option value="<?= $teacher['id'] ?>"><?= htmlspecialchars($teacher['full_name']) ?></option>
              <?php endwhile; ?>
            </select>
          </div>
        </div>
        <div class="mt-6 flex justify-end space-x-3">
          <button type="button" onclick="document.getElementById('editSubjectModal').classList.add('hidden')" class="px-4 py-2 border rounded-lg hover:bg-gray-100">Cancel</button>
          <button type="submit" name="edit_subject" class="px-4 py-2 bg-green-600 text-white rounded-lg hover:bg-green-700">Update Subject</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    // Class selection
    document.getElementById('classSelect').addEventListener('change', function() {
      const classId = this.value;
      if (classId) {
        window.location.href = `<?= $_SERVER['PHP_SELF'] ?>?class_id=${classId}`;
      } else {
        window.location.href = `<?= $_SERVER['PHP_SELF'] ?>`;
      }
    });

    // Tab switching
    function openTab(tabName) {
      const tabContents = document.getElementsByClassName('tab-content');
      for (let i = 0; i < tabContents.length; i++) {
        tabContents[i].classList.add('hidden');
      }
      
      const tabButtons = document.getElementsByClassName('tab-btn');
      for (let i = 0; i < tabButtons.length; i++) {
        tabButtons[i].classList.remove('border-blue-600', 'text-blue-600');
        tabButtons[i].classList.add('border-transparent', 'text-gray-500');
      }
      
      document.getElementById(tabName).classList.remove('hidden');
      document.querySelector(`button[data-tab="${tabName}"]`).classList.remove('border-transparent', 'text-gray-500');
      document.querySelector(`button[data-tab="${tabName}"]`).classList.add('border-blue-600', 'text-blue-600');
    }

    // Open edit subject modal
    function openEditSubjectModal(subjectId, subjectName, teacherId) {
      document.getElementById('editSubjectId').value = subjectId;
      document.getElementById('editSubjectName').value = subjectName;
      document.getElementById('editSubjectTeacher').value = teacherId;
      document.getElementById('editSubjectModal').classList.remove('hidden');
    }

    // Toast notification
    const toast = document.getElementById('toast');
    if (toast) {
      toast.classList.add('toast-show');
      setTimeout(() => {
        toast.classList.remove('toast-show');
      }, 5000);
    }

    // Set initial tab based on URL hash or default to students
    const urlHash = window.location.hash.substring(1);
    const initialTab = ['students', 'subjects', 'teacher', 'sections'].includes(urlHash) ? urlHash : 'students';
    openTab(initialTab);
  </script>
</body>
</html>
