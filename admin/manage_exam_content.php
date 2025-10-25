<?php
include '../partials/dbconnect.php';

class ExamManager
{
  private $conn;
  private $user_type;
  private $school_id;

  public function __construct($conn)
  {
    $this->conn = $conn;
    $this->user_type = $_SESSION['user_type'] ?? '';
    $this->school_id = $_SESSION['school_id'] ?? 0;
  }

  public function handleRequest()
  {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
      $action = $_POST['action'] ?? '';

      switch ($action) {
        case 'add':
          $this->addExam();
          break;
        case 'edit':
          $this->editExam();
          break;
        case 'delete':
          $this->deleteExam();
          break;
      }
    }
  }

  private function addExam()
  {
    $exam_name = $_POST['exam_name'] ?? '';
    $class_id = $_POST['class_id'] ?? '';
    $exam_type = 'Terminal';
    $subject_ids = $_POST['subject_id'] ?? [];
    $full_marks = $_POST['full_marks'] ?? [];
    $pass_marks = $_POST['pass_marks'] ?? [];

    if (empty($exam_name) || empty($class_id) || empty($subject_ids)) {
      $this->showAlert('Please fill all required fields.');
      exit;
    }

    if ($class_id === 'all') {
      $this->createGlobalExam($exam_name, $exam_type, $subject_ids, $full_marks, $pass_marks);
    } else {
      $this->createClassExam($exam_name, $exam_type, $class_id, $subject_ids, $full_marks, $pass_marks);
    }

    $this->redirect('manage_exams.php');
  }

  private function createGlobalExam($exam_name, $exam_type, $subject_ids, $full_marks, $pass_marks)
  {
    // Map subjects by name to reuse full/pass marks across classes
    $marksMap = [];
    foreach ($subject_ids as $i => $sid) {
      $res = $this->conn->query("SELECT name FROM subjects WHERE id = " . (int) $sid);
      if ($row = $res->fetch_assoc()) {
        $marksMap[$row['name']] = [
          'full' => (int) $full_marks[$i],
          'pass' => (int) $pass_marks[$i]
        ];
      }
    }

    // Create ONE global exam (no class_id, NULL class_id for global)
    $stmt = $this->conn->prepare("INSERT INTO exams (exam_name, exam_type, school_id, created_at) VALUES (?, ?, ?, NOW())");
    $stmt->bind_param("ssi", $exam_name, $exam_type, $this->school_id);
    $stmt->execute();
    $exam_id = $stmt->insert_id;

    // Attach all subjects from all classes to this one exam
    $class_q = $this->conn->query("SELECT id FROM classes " . ($this->user_type !== 'superadmin' ? "WHERE school_id = $this->school_id" : ""));
    while ($cls = $class_q->fetch_assoc()) {
      $cid = $cls['id'];
      $sub_q = $this->conn->query("SELECT id, name FROM subjects WHERE class_id = $cid");
      while ($sub = $sub_q->fetch_assoc()) {
        $sid = $sub['id'];
        $name = $sub['name'];
        $fm = $marksMap[$name]['full'] ?? 0;
        $pm = $marksMap[$name]['pass'] ?? 0;

        $ins = $this->conn->prepare("INSERT INTO exam_subjects (exam_id, subject_id, full_marks, pass_marks) VALUES (?, ?, ?, ?)");
        $ins->bind_param("iiii", $exam_id, $sid, $fm, $pm);
        $ins->execute();
      }
    }
  }

  private function createClassExam($exam_name, $exam_type, $class_id, $subject_ids, $full_marks, $pass_marks)
  {
    $stmt = $this->conn->prepare("INSERT INTO exams (exam_name, exam_type, class_id, school_id, created_at) VALUES (?, ?, ?, ?, NOW())");
    $stmt->bind_param("ssii", $exam_name, $exam_type, $class_id, $this->school_id);
    $stmt->execute();
    $exam_id = $stmt->insert_id;

    foreach ($subject_ids as $i => $sid) {
      $fm = (int) $full_marks[$i];
      $pm = (int) $pass_marks[$i];
      $ins = $this->conn->prepare("INSERT INTO exam_subjects (exam_id, subject_id, full_marks, pass_marks) VALUES (?, ?, ?, ?)");
      $ins->bind_param("iiii", $exam_id, $sid, $fm, $pm);
      $ins->execute();
    }
  }

  private function editExam()
  {
    $exam_id = $_POST['exam_id'] ?? 0;
    $name = $_POST['exam_name'] ?? '';
    $class_id = $_POST['class_id'] ?? '';
    $subject_ids = $_POST['subject_id'] ?? [];
    $full_marks = $_POST['full_marks'] ?? [];
    $pass_marks = $_POST['pass_marks'] ?? [];

    if (empty($exam_id)) {
      $this->showAlert('Missing exam ID.');
      exit;
    }

    // Get current exam details to check if it was a global exam
    $current_exam = $this->conn->query("SELECT class_id FROM exams WHERE id = " . (int) $exam_id)->fetch_assoc();
    $was_global = is_null($current_exam['class_id']);

    // Update exam (if this is being changed to "all classes", set class_id to NULL)
    if ($class_id === 'all') {
      $stmt = $this->conn->prepare("UPDATE exams SET exam_name = ?, class_id = NULL WHERE id = ?");
      $stmt->bind_param("si", $name, $exam_id);
    } else {
      $stmt = $this->conn->prepare("UPDATE exams SET exam_name = ?, class_id = ? WHERE id = ?");
      $stmt->bind_param("sii", $name, $class_id, $exam_id);
    }
    $stmt->execute();

    // Delete existing subjects
    $this->conn->query("DELETE FROM exam_subjects WHERE exam_id = " . (int) $exam_id);

    // If changing to global exam, attach subjects from all classes
    if ($class_id === 'all') {
      // Map subjects by name to reuse full/pass marks across classes
      $marksMap = [];
      foreach ($subject_ids as $i => $sid) {
        $res = $this->conn->query("SELECT name FROM subjects WHERE id = " . (int) $sid);
        if ($row = $res->fetch_assoc()) {
          $marksMap[$row['name']] = [
            'full' => (int) $full_marks[$i],
            'pass' => (int) $pass_marks[$i]
          ];
        }
      }

      // Attach all subjects from all classes to this exam
      $class_q = $this->conn->query("SELECT id FROM classes " . ($this->user_type !== 'superadmin' ? "WHERE school_id = $this->school_id" : ""));
      while ($cls = $class_q->fetch_assoc()) {
        $cid = $cls['id'];
        $sub_q = $this->conn->query("SELECT id, name FROM subjects WHERE class_id = $cid");
        while ($sub = $sub_q->fetch_assoc()) {
          $sid = $sub['id'];
          $name = $sub['name'];
          $fm = $marksMap[$name]['full'] ?? 0;
          $pm = $marksMap[$name]['pass'] ?? 0;

          $ins = $this->conn->prepare("INSERT INTO exam_subjects (exam_id, subject_id, full_marks, pass_marks) VALUES (?, ?, ?, ?)");
          $ins->bind_param("iiii", $exam_id, $sid, $fm, $pm);
          $ins->execute();
        }
      }
    } else {
      // For class-specific exam, just add the selected subjects
      foreach ($subject_ids as $i => $sid) {
        $fm = (int) $full_marks[$i];
        $pm = (int) $pass_marks[$i];
        $ins = $this->conn->prepare("INSERT INTO exam_subjects (exam_id, subject_id, full_marks, pass_marks) VALUES (?, ?, ?, ?)");
        $ins->bind_param("iiii", $exam_id, $sid, $fm, $pm);
        $ins->execute();
      }
    }

    $this->redirect('manage_exams.php');
  }

  private function deleteExam()
  {
    $exam_id = $_POST['exam_id'] ?? 0;
    $this->conn->query("DELETE FROM exam_subjects WHERE exam_id = " . (int) $exam_id);
    $this->conn->query("DELETE FROM exams WHERE id = " . (int) $exam_id);
    $this->redirect('manage_exams.php');
  }

  public function getExams($class_filter = 'all')
  {
    $whereClass = ($class_filter !== 'all') ? "AND c.id = " . (int) $class_filter : '';

    $query = "
            SELECT e.*, c.grade, c.section
            FROM exams e
            LEFT JOIN classes c ON e.class_id = c.id
            " . ($this->user_type !== 'superadmin'
      ? "WHERE e.school_id = $this->school_id $whereClass"
      : ($whereClass ? "WHERE 1=1 $whereClass" : "")) . "
            ORDER BY e.id DESC
        ";

    return $this->conn->query($query);
  }

  public function getClasses()
  {
    $query = "SELECT * FROM classes " . ($this->user_type !== 'superadmin' ? "WHERE school_id = $this->school_id" : "") . " ORDER BY grade ASC";
    return $this->conn->query($query);
  }

  public function getAllSubjects()
  {
    $query = "SELECT MIN(id) AS id, name FROM subjects " . ($this->user_type !== 'superadmin' ? "WHERE school_id = $this->school_id" : "") . " GROUP BY name";
    return $this->conn->query($query);
  }

  public function getSubjectsForSelect()
  {
    $query = "SELECT id,name,class_id FROM subjects " . ($this->user_type !== 'superadmin' ? "WHERE school_id = $this->school_id" : "") . " ORDER BY name";
    $result = $this->conn->query($query);
    $subjects = [];
    while ($row = $result->fetch_assoc()) {
      $subjects[] = $row;
    }
    return $subjects;
  }

  private function showAlert($message)
  {
    echo "<script>alert('" . addslashes($message) . "'); window.history.back();</script>";
  }

  private function redirect($url)
  {
    header("Location: $url");
    exit;
  }
}

// Initialize and handle request
$examManager = new ExamManager($conn);
$examManager->handleRequest();

// Get data for display
$class_filter = $_GET['filter_class'] ?? 'all';
$exams = $examManager->getExams($class_filter);
$class_result = $examManager->getClasses();
$all_subjects = $examManager->getAllSubjects();
$subjects_for_select = $examManager->getSubjectsForSelect();
?>
<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8" />
  <title>Manage Exams</title>
  <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-100 p-6">

  <!-- Filter -->
  <div class="mb-4 max-w-6xl mx-auto">
    <label class="font-medium text-gray-700">Filter by Class:</label>
    <select name="filter_class" id="filterClass" class="border rounded px-3 py-1">
      <option value="all" <?= $class_filter === 'all' ? 'selected' : '' ?>>All Classes</option>
      <?php $class_result->data_seek(0);
      while ($row = $class_result->fetch_assoc()): ?>
        <option value="<?= $row['id'] ?>" <?= $class_filter == $row['id'] ? 'selected' : '' ?>>
          Grade <?= $row['grade'] ?> - <?= $row['section'] ?>
        </option>
      <?php endwhile; ?>
    </select>
  </div>

  <!-- Exams Table -->
  <div class="bg-white p-6 rounded-lg shadow max-w-6xl mx-auto mb-8">
    <div class="flex justify-between items-center mb-4">
      <h1 class="text-2xl font-bold">📋 Exams List</h1>
      <button onclick="openExamModal()" class="bg-blue-600 text-white px-4 py-2 rounded">➕ Add Exam</button>
    </div>
    <div class="overflow-x-auto">
      <table class="w-full table-auto border-collapse border">
        <thead>
          <tr class="bg-gray-200 text-left">
            <th class="p-3 border">S.No.</th>
            <th class="p-3 border">Exam Name</th>
            <th class="p-3 border">Class</th>
            <th class="p-3 border">Type</th>
            <th class="p-3 border">Actions</th>
          </tr>
        </thead>
        <tbody id="examTableBody">
          <?php if ($exams->num_rows > 0):
            $i = 1;
            while ($row = $exams->fetch_assoc()): ?>
              <tr class="hover:bg-gray-100">
                <td class="p-3 border"><?= $i++ ?></td>
                <td class="p-3 border"><?= htmlspecialchars($row['exam_name']) ?></td>
                <td class="p-3 border">
                  <?= $row['class_id'] ? "Grade {$row['grade']} - {$row['section']}" : "All Classes" ?>
                </td>
                <td class="p-3 border"><?= htmlspecialchars($row['exam_type']) ?></td>
                <td class="p-3 border">
                  <button onclick='openEditModal(<?= json_encode($row) ?>)'
                    class="px-3 py-1 bg-yellow-400 text-white rounded">✏️</button>
                  <button onclick='openDeleteModal(<?= $row["id"] ?>, "<?= addslashes($row["exam_name"]) ?>")'
                    class="px-3 py-1 bg-red-500 text-white rounded">🗑️</button>
                </td>
              </tr>
            <?php endwhile; else: ?>
            <tr>
              <td colspan="5" class="text-center p-4 text-gray-500">No exams found.</td>
            </tr>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

  <!-- Add Exam Modal -->
  <div id="examModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center"
    onclick="closeModal(event)">
    <div onclick="event.stopPropagation();"
      class="bg-white max-w-3xl w-full p-6 rounded-xl shadow-xl overflow-y-auto max-h-[90vh]">
      <h2 class="text-xl font-bold mb-4">➕ Create Terminal Exam</h2>
      <form method="POST">
        <input type="hidden" name="action" value="add" />
        <div class="mb-4">
          <label class="block font-medium">Exam Name</label>
          <input type="text" name="exam_name" required class="w-full border px-3 py-2 rounded" />
        </div>
        <div class="mb-4">
          <label class="block font-medium">Select Class</label>
          <select name="class_id" id="class_id" class="w-full border px-3 py-2 rounded" onchange="loadSubjects()">
            <option value="">-- Select --</option>
            <option value="all">All Classes</option>
            <?php $class_result->data_seek(0);
            while ($row = $class_result->fetch_assoc()): ?>
              <option value="<?= $row['id'] ?>">Grade <?= $row['grade'] ?> - <?= $row['section'] ?></option>
            <?php endwhile; ?>
          </select>
        </div>
        <div id="subjectContainer" class="space-y-3 hidden"></div>
        <div class="text-right mt-4">
          <button type="submit" class="px-5 py-2 bg-blue-600 text-white rounded">Create</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Edit Modal -->
  <div id="editExamModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center"
    onclick="closeEditModal(event)">
    <div onclick="event.stopPropagation();"
      class="bg-white max-w-3xl w-full p-6 rounded-xl shadow-xl overflow-y-auto max-h-[90vh]">
      <h2 class="text-xl font-bold mb-4">✏️ Edit Exam</h2>
      <form method="POST" id="editExamForm">
        <input type="hidden" name="action" value="edit" />
        <input type="hidden" name="exam_id" id="edit_exam_id" />
        <div class="mb-4">
          <label class="block font-medium">Exam Name</label>
          <input type="text" name="exam_name" id="edit_exam_name" required class="w-full border px-3 py-2 rounded" />
        </div>
        <div class="mb-4">
          <label class="block font-medium">Select Class</label>
          <select name="class_id" id="edit_class_id" class="w-full border px-3 py-2 rounded"
            onchange="loadEditSubjects(document.getElementById('edit_exam_id').value, this.value)">
            <option value="">-- Select --</option>
            <option value="all">All Classes</option>
            <?php $class_result->data_seek(0);
            while ($row = $class_result->fetch_assoc()): ?>
              <option value="<?= $row['id'] ?>">Grade <?= $row['grade'] ?> - <?= $row['section'] ?></option>
            <?php endwhile; ?>
          </select>
        </div>
        <div id="editSubjectContainer" class="space-y-3"></div>
        <div class="text-right mt-4">
          <button type="submit" class="px-5 py-2 bg-yellow-500 text-white rounded">Update</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Delete Modal -->
  <div id="deleteExamModal" class="fixed inset-0 bg-black/50 hidden z-50 flex items-center justify-center"
    onclick="closeDeleteModal(event)">
    <div onclick="event.stopPropagation();" class="bg-white max-w-md w-full p-6 rounded-xl shadow-xl">
      <h2 class="text-xl font-bold mb-4 text-red-600">🗑️ Confirm Delete</h2>
      <p>Are you sure you want to delete the exam: <strong id="deleteExamName"></strong>?</p>
      <form method="POST" class="mt-6" id="deleteExamForm">
        <input type="hidden" name="action" value="delete" />
        <input type="hidden" name="exam_id" id="delete_exam_id" />
        <div class="flex justify-end gap-4">
          <button type="button" onclick="closeDeleteModal()"
            class="px-4 py-2 bg-gray-300 rounded hover:bg-gray-400">Cancel</button>
          <button type="submit" class="px-4 py-2 bg-red-600 text-white rounded hover:bg-red-700">Delete</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    const subjects = <?= json_encode($subjects_for_select) ?>;

    function openExamModal() {
      document.getElementById('examModal').classList.remove('hidden');
    }

    function closeModal(event) {
      if (!event || event.target.id === 'examModal') {
        document.getElementById('examModal').classList.add('hidden');
      }
    }

    function openEditModal(exam) {
      document.getElementById('editExamModal').classList.remove('hidden');
      document.getElementById('edit_exam_id').value = exam.id;
      document.getElementById('edit_exam_name').value = exam.exam_name;

      // Set the class selection (use 'all' for NULL/global exams)
      document.getElementById('edit_class_id').value = exam.class_id === null ? 'all' : exam.class_id;

      // Load subjects for the current class selection
      loadEditSubjects(exam.id, exam.class_id === null ? 'all' : exam.class_id);
    }

    function closeEditModal(event) {
      if (!event || event.target.id === 'editExamModal') {
        document.getElementById('editExamModal').classList.add('hidden');
      }
    }

    async function loadEditSubjects(exam_id, class_id) {
      const container = document.getElementById('editSubjectContainer');
      container.innerHTML = '<div class="text-center py-4">Loading subjects...</div>';

      try {
        const response = await fetch(`fetch_exam_subjects.php?exam_id=${exam_id}`);
        if (!response.ok) throw new Error('Network response was not ok');

        const data = await response.json();

        if (!data.success) {
          throw new Error(data.error || 'Failed to load subjects');
        }

        container.innerHTML = '';

        if (data.data.length === 0) {
          container.innerHTML = '<div class="text-center py-4 text-gray-500">No subjects found for this exam</div>';
          return;
        }

        // Display each subject with its marks
        data.data.forEach(subject => {
          container.innerHTML += `
                <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                    <input type="hidden" name="subject_id[]" value="${subject.subject_id}">
                    <input type="text" value="${subject.name}" disabled class="border px-2 py-1 bg-gray-100 rounded">
                    <input type="number" name="full_marks[]" value="${subject.full_marks}" 
                           placeholder="Full Marks" required class="border px-2 py-1 rounded">
                    <input type="number" name="pass_marks[]" value="${subject.pass_marks}" 
                           placeholder="Pass Marks" required class="border px-2 py-1 rounded">
                </div>`;
        });

      } catch (error) {
        console.error('Error loading subjects:', error);
        container.innerHTML = `
            <div class="text-center py-4 text-red-500">
                Error: ${error.message}
                <button onclick="loadEditSubjects(${exam_id}, '${class_id}')" 
                        class="ml-2 px-2 py-1 bg-blue-500 text-white rounded text-sm">
                    Retry
                </button>
            </div>`;
      }
    }

    function openDeleteModal(id, name) {
      document.getElementById('deleteExamModal').classList.remove('hidden');
      document.getElementById('delete_exam_id').value = id;
      document.getElementById('deleteExamName').innerText = name;
    }

    function closeDeleteModal(event) {
      if (!event || event.target.id === 'deleteExamModal') {
        document.getElementById('deleteExamModal').classList.add('hidden');
      }
    }

    function loadSubjects() {
      const classId = document.getElementById("class_id").value;
      const container = document.getElementById("subjectContainer");
      container.innerHTML = "";

      if (!classId) {
        container.classList.add("hidden");
        return;
      }

      let filtered = (classId === "all")
        ? [...new Map(subjects.map(s => [s.name, s])).values()]
        : subjects.filter(s => s.class_id == classId);

      if (filtered.length) {
        filtered.forEach(s => {
          container.innerHTML += `
            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
              <input type="hidden" name="subject_id[]" value="${s.id}">
              <input type="text" value="${s.name}" disabled class="border px-2 py-1 bg-gray-100 rounded" />
              <input type="number" name="full_marks[]" placeholder="Full Marks" required class="border px-2 py-1 rounded" />
              <input type="number" name="pass_marks[]" placeholder="Pass Marks" required class="border px-2 py-1 rounded" />
            </div>`;
        });
        container.classList.remove("hidden");
      } else {
        container.classList.add("hidden");
      }
    }

    document.getElementById("filterClass").addEventListener("change", function () {
      window.location = "manage_exams.php?filter_class=" + this.value;
    });

    // Make sure the edit class dropdown triggers subject loading
    document.getElementById("edit_class_id").addEventListener("change", function () {
      const examId = document.getElementById("edit_exam_id").value;
      loadEditSubjects(examId, this.value);
    });
  </script>
</body>

</html>