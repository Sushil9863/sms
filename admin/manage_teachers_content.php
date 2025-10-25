<?php
require 'check_admin.php';
require '../classes/dbconnect.php';
require '../classes/Teacher.php';
require '../partials/algorithms.php';
require '../classes/PDFExporter.php';


// Debug: Check if file is being accessed
error_log("manage_teachers_content.php accessed via: " . $_SERVER['REQUEST_METHOD']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  error_log("POST data received: " . print_r($_POST, true));
  error_log("Session school_id: " . ($_SESSION['school_id'] ?? 'NOT SET'));
}



// Initialize database connection
$db = new DatabaseConnection();
$school_id = $_SESSION['school_id'] ?? null;

if (!$school_id) {
  die("Invalid access: School not identified.");
}

// Initialize teacher manager
$teacherManager = new Teacher($db, $school_id);

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  $action = $_POST['action'] ?? '';

  if ($action === 'add') {
    $rawPassword = $_POST['password'];
    $data = [
      'full_name' => $_POST['full_name'],
      'address' => $_POST['address'],
      'phone' => $_POST['phone'],
      'email' => $_POST['email'],
      'username' => $_POST['username'],
      'password' => $rawPassword
    ];

    $errors = $teacherManager->validateTeacherData($data);

    error_log("Add teacher attempt with data: " . print_r($data, true));

    error_log("Validation errors: " . print_r($errors, true));

    if (empty($errors)) {
      error_log("No validation errors, attempting to add teacher...");

       $data['password'] = custom_password_hash($rawPassword);

      $result = $teacherManager->addTeacher($data);

      if ($result) {
        $_SESSION['message'] = "Teacher added successfully";
        error_log("Teacher added successfully");
      } else {
        $_SESSION['error'] = "Failed to add teacher to database. Please check if username/email already exists.";
        error_log("Failed to add teacher");
      }

      header("Location: manage_teachers.php");
      exit;
    } else {
      $_SESSION['error'] = "Validation errors: " . implode(", ", $errors);
      header("Location: manage_teachers.php");
      exit;
    }
  } elseif ($action === 'edit') {
    $data = [
      'teacher_id' => (int) $_POST['teacher_id'],
      'full_name' => trim($_POST['full_name']),
      'address' => trim($_POST['address']),
      'phone' => trim($_POST['phone']),
      'email' => trim($_POST['email'])
    ];

    error_log("Edit request received: " . print_r($data, true));

    $errors = $teacherManager->validateTeacherData($data, true);

    if (empty($errors)) {
      if ($teacherManager->updateTeacher($data)) {
        $_SESSION['message'] = "Teacher updated successfully";
      } else {
        $_SESSION['error'] = "Failed to update teacher. Check error logs.";
      }
    } else {
      $_SESSION['error'] = "Validation errors: " . implode(", ", $errors);
    }
    header("Location: manage_teachers.php");
    exit;
  } elseif ($action === 'delete') {
    error_log("Attempting to delete teacher with ID: " . $_POST['teacher_id']);
    $id = (int) $_POST['teacher_id'];
    if ($teacherManager->deleteTeacher($id)) {
      error_log("Successfully deleted teacher ID: $id");
      $_SESSION['message'] = "Teacher deleted successfully";
    } else {
      error_log("FAILED to delete teacher ID: $id");
      $_SESSION['error'] = "Failed to delete teacher";
    }
    header("Location: manage_teachers.php");
    exit;
  }
}

// Get all teachers
$teachers = $teacherManager->getAllTeachers();

// PDF Export if requested
if (isset($_GET['export']) && $_GET['export'] === 'pdf') {
  // Define the columns you want to export with their display names
  $columns = [
    'teacher_id' => 'ID',
    'full_name' => 'Full Name',
    'email' => 'Email',
    'phone' => 'Phone',
    'address' => 'Address',
    'username' => 'Username'
  ];

  // Prepare the data - ensure it only contains the columns we want
  $exportData = [];
  foreach ($teachers as $teacher) {
    $exportData[] = [
      'teacher_id' => $teacher['teacher_id'] ?? '',
      'full_name' => $teacher['full_name'] ?? '',
      'email' => $teacher['email'] ?? '',
      'phone' => $teacher['phone'] ?? '',
      'address' => $teacher['address'] ?? '',
      'username' => $teacher['username'] ?? ''
    ];
  }

  // Use the reusable PDFExporter
  PDFExporter::exportToPDF(
    $exportData,
    $columns,
    'Teachers List - ' . date('Y-m-d'),
    'teachers_list.pdf'
  );
}
?>

<!DOCTYPE html>
<html lang="en">

<head>
  <meta charset="UTF-8">
  <title>Manage Teachers</title>
  <script src="https://cdn.tailwindcss.com"></script>
  <style>
    .error-message {
      color: #ef4444;
      font-size: 0.75rem;
      margin-top: 0.25rem;
      display: none;
    }

    .input-error {
      border-color: #ef4444 !important;
      background-color: #fee2e2 !important;
    }

    .input-success {
      border-color: #10b981 !important;
    }
  </style>
</head>

<body class="bg-gradient-to-r from-blue-100 to-purple-100 min-h-screen p-6">
  <div class="max-w-6xl mx-auto bg-white rounded-lg shadow p-6">
    <div class="flex justify-between items-center mb-4">
      <h1 class="text-2xl font-bold text-gray-800">👩‍🏫 Manage Teachers</h1>
      <div>
        <a href="?export=pdf" target="_blank" class="bg-red-600 text-white px-4 py-2 rounded hover:bg-red-700">📄 Export
          PDF</a>
        <button onclick="openAddModal()" class="ml-2 bg-blue-600 hover:bg-blue-700 text-white px-4 py-2 rounded">+ Add
          Teacher</button>
      </div>
    </div>


    <?php if (isset($_SESSION['message'])): ?>
      <div class="bg-green-100 border border-green-400 text-green-700 px-4 py-3 rounded mb-4">
        <?= $_SESSION['message']; ?>
        <?php unset($_SESSION['message']); ?>
      </div>
    <?php endif; ?>

    <?php if (isset($_SESSION['error'])): ?>
      <div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
        <?= $_SESSION['error']; ?>
        <?php unset($_SESSION['error']); ?>
      </div>
    <?php endif; ?>

    
    <div class="mb-4">
      <input type="text" id="searchInput" onkeyup="filterTable('searchInput','teacherTable')"
        placeholder="Search by name..." class="w-full md:w-64 px-4 py-2 rounded border border-gray-300 shadow-sm">
    </div>

    <table id="teacherTable" class="min-w-full bg-white border text-sm">
      <thead class="bg-gray-100 text-gray-600 uppercase">
        <tr>
          <th class="py-3 px-6 text-left">Full Name</th>
          <th class="py-3 px-6 text-left">Address</th>
          <th class="py-3 px-6 text-left">Phone</th>
          <th class="py-3 px-6 text-left">Email</th>
          <th class="py-3 px-6 text-left">Username</th>
          <th class="py-3 px-6 text-center">Actions</th>
        </tr>
      </thead>
      <tbody>
        <?php while ($row = $teachers->fetch_assoc()): ?>
          <tr class="border-t hover:bg-gray-50">
            <td class="py-3 px-6"><?= htmlspecialchars($row['full_name']) ?></td>
            <td class="py-3 px-6"><?= htmlspecialchars($row['address']) ?></td>
            <td class="py-3 px-6"><?= htmlspecialchars($row['phone']) ?></td>
            <td class="py-3 px-6"><?= htmlspecialchars($row['email']) ?></td>
            <td class="py-3 px-6"><?= htmlspecialchars($row['username']) ?></td>
            <td class="py-3 px-6 text-center space-x-2">
              <button onclick='openEditModal({
        id: <?= $row["id"] ?>,
        full_name: "<?= addslashes($row['full_name']) ?>",
        address: "<?= addslashes($row['address']) ?>", 
        phone: "<?= addslashes($row['phone']) ?>",
        email: "<?= addslashes($row['email']) ?>"
    })' class="bg-yellow-500 hover:bg-yellow-600 text-white px-3 py-1 rounded text-sm">
                Edit
              </button>
              <button onclick='openDeleteModal(<?= $row["id"] ?>)'
                class="bg-red-500 hover:bg-red-600 text-white px-3 py-1 rounded text-sm">
                Delete
              </button>
            </td>
          </tr>
        <?php endwhile; ?>
      </tbody>
    </table>
  </div>

  <!-- Add/Edit Modal -->
  <div id="teacherModal" onclick="closeModal(event)"
    class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm flex items-center justify-center z-50">
    <div id="modalBox" class="animate-fade-in p-8 rounded-2xl shadow-2xl w-full max-w-xl transition duration-300 ease-in-out
      filter hover:brightness-110" onclick="event.stopPropagation();">
      <h2 id="modalTitle" class="text-2xl font-bold text-white mb-6 text-center">➕ Add Teacher</h2>
      <form method="POST" class="space-y-4" id="teacherForm">
        <input type="hidden" name="action" id="formAction" value="add">
        <input type="hidden" name="teacher_id" id="teacher_id">

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-white font-medium mb-1">Full Name</label>
            <input type="text" name="full_name" id="full_name" required
              class="w-full px-4 py-2 rounded bg-white/70 border border-white text-gray-800"
              onkeyup="validateFullName(this)" />
            <div id="full_name_error" class="error-message">Full name must be 3-50 characters and contain only letters
              and spaces</div>
          </div>
          <div>
            <label class="block text-white font-medium mb-1">Address</label>
            <input type="text" name="address" id="address" required
              class="w-full px-4 py-2 rounded bg-white/70 border border-white text-gray-800"
              onkeyup="validateAddress(this)" />
            <div id="address_error" class="error-message">Address must be 5-100 characters</div>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label class="block text-white font-medium mb-1">Phone</label>
            <input type="text" name="phone" id="phone" required
              class="w-full px-4 py-2 rounded bg-white/70 border border-white text-gray-800"
              onkeyup="validatePhone(this)" />
            <div id="phone_error" class="error-message">Phone must be 10-15 digits and valid</div>
          </div>
          <div>
            <label class="block text-white font-medium mb-1">Email</label>
            <input type="email" name="email" id="email" required
              class="w-full px-4 py-2 rounded bg-white/70 border border-white text-gray-800"
              onkeyup="validateEmail(this)" />
            <div id="email_error" class="error-message">Please enter a valid email address</div>
          </div>
        </div>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4" id="authFields">
          <div>
            <label class="block text-white font-medium mb-1">Username</label>
            <input type="text" name="username" id="username"
              class="w-full px-4 py-2 rounded bg-white/70 border border-white text-gray-800"
              onkeyup="validateUsername(this)" />
            <div id="username_error" class="error-message">Username must be 4-20 characters (letters, numbers, _)</div>
          </div>
          <div>
            <label class="block text-white font-medium mb-1">Password</label>
            <input type="password" name="password" id="password"
              class="w-full px-4 py-2 rounded bg-white/70 border border-white text-gray-800"
              onkeyup="validatePassword(this)" />
            <div id="password_error" class="error-message">Password must be 8-20 characters with at least one uppercase,
              one lowercase, and one number</div>
          </div>
        </div>

        <div class="flex justify-end space-x-3 mt-4">
          <button type="button" onclick="closeAllModals()"
            class="px-4 py-2 rounded bg-gray-300 hover:bg-gray-400 font-semibold">Cancel</button>
          <button type="submit" id="submitBtn"
            class="px-6 py-2 rounded bg-gradient-to-r from-blue-600 to-indigo-600 text-white hover:scale-105 hover:shadow-xl font-semibold">Save</button>
        </div>
      </form>
    </div>
  </div>

  <!-- Delete Modal -->
  <div id="deleteModal" onclick="closeModal(event)"
    class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm flex items-center justify-center z-50">
    <div class="glass animate-fade-in p-8 rounded-2xl shadow-2xl w-full max-w-md text-center transition duration-300 ease-in-out
      hover:ring-4 hover:ring-red-400 hover:ring-offset-2
      hover:shadow-[0_0_30px_rgba(220,38,38,0.6)] filter hover:brightness-110" onclick="event.stopPropagation();">
      <form method="POST" id="deleteForm">
        <input type="hidden" name="action" value="delete">
        <input type="hidden" name="teacher_id" id="delete_id">
        <h3 class="text-xl font-bold text-white mb-4">⚠️ Confirm Deletion</h3>
        <p class="text-white mb-6">Are you sure you want to delete this teacher?</p>
        <div class="flex justify-center space-x-4">
          <button type="button" onclick="closeAllModals()"
            class="px-4 py-2 rounded bg-gray-300 hover:bg-gray-400 font-semibold">Cancel</button>
          <button type="submit"
            class="px-6 py-2 rounded bg-gradient-to-r from-red-600 to-pink-600 text-white hover:scale-105 hover:shadow-xl font-semibold">Delete</button>
        </div>
      </form>
    </div>
  </div>

  <script>
    // Validation patterns
    const patterns = {
      full_name: /^[a-zA-Z\s]{3,50}$/,
      address: /^.{5,100}$/,
      phone: /^[\d\s\-+]{10,15}$/,
      email: /^[^\s@]+@[^\s@]+\.[^\s@]+$/,
      username: /^[a-zA-Z0-9_]{4,20}$/,
      password: /^(?=.*[a-z])(?=.*[A-Z])(?=.*\d).{8,20}$/
    };

    // Validation messages
    const validationMessages = {
      full_name: "Full name must be 3-50 characters and contain only letters and spaces",
      address: "Address must be 5-100 characters",
      phone: "Phone must be 10-15 digits and valid",
      email: "Please enter a valid email address",
      username: "Username must be 4-20 characters (letters, numbers, _)",
      password: "Password must be 8-20 characters with at least one uppercase, one lowercase, and one number"
    };

    // Validate field based on pattern
    function validateField(field, pattern) {
      const value = field.value.trim();
      const errorElement = document.getElementById(`${field.id}_error`);

      if (value === '') {
        field.classList.remove('input-success');
        field.classList.remove('input-error');
        errorElement.style.display = 'none';
        return false;
      }

      if (pattern.test(value)) {
        field.classList.add('input-success');
        field.classList.remove('input-error');
        errorElement.style.display = 'none';
        return true;
      } else {
        field.classList.add('input-error');
        field.classList.remove('input-success');
        errorElement.textContent = validationMessages[field.id];
        errorElement.style.display = 'block';
        return false;
      }
    }

    // Individual validation functions for each field
    function validateFullName(field) {
      return validateField(field, patterns.full_name);
    }

    function validateAddress(field) {
      return validateField(field, patterns.address);
    }

    function validatePhone(field) {
      return validateField(field, patterns.phone);
    }

    function validateEmail(field) {
      return validateField(field, patterns.email);
    }

    function validateUsername(field) {
      return validateField(field, patterns.username);
    }

    function validatePassword(field) {
      return validateField(field, patterns.password);
    }

    // Form validation before submission
    function validateForm() {
      let isValid = true;

      // Check all required fields based on form action
      const formAction = document.getElementById('formAction').value;

      // Always validate these fields
      isValid = validateFullName(document.getElementById('full_name')) && isValid;
      isValid = validateAddress(document.getElementById('address')) && isValid;
      isValid = validatePhone(document.getElementById('phone')) && isValid;
      isValid = validateEmail(document.getElementById('email')) && isValid;

      // Only validate username/password for add action
      if (formAction === 'add') {
        isValid = validateUsername(document.getElementById('username')) && isValid;
        isValid = validatePassword(document.getElementById('password')) && isValid;
      }

      return isValid;
    }

    // Attach form validation to submit event
    document.getElementById('teacherForm').addEventListener('submit', function (e) {
      if (!validateForm()) {
        e.preventDefault();
        // Highlight all invalid fields
        document.querySelectorAll('input').forEach(input => {
          if (input.value.trim() === '' && input.required) {
            input.classList.add('input-error');
            const errorElement = document.getElementById(`${input.id}_error`);
            errorElement.textContent = 'This field is required';
            errorElement.style.display = 'block';
          }
        });
      }
    });

    function closeModal(e) {
      if (e.target.id === "teacherModal" || e.target.id === "deleteModal") {
        e.target.classList.add("hidden");
      }
    }

    function closeAllModals() {
      document.getElementById("teacherModal").classList.add("hidden");
      document.getElementById("deleteModal").classList.add("hidden");
    }

    function openAddModal() {
      document.getElementById("modalTitle").innerText = "➕ Add Teacher";
      document.getElementById("formAction").value = "add";
      document.getElementById("teacher_id").value = "";
      document.getElementById("full_name").value = "";
      document.getElementById("address").value = "";
      document.getElementById("phone").value = "";
      document.getElementById("email").value = "";
      document.getElementById("username").value = "";
      document.getElementById("password").value = "";
      document.getElementById("authFields").classList.remove("hidden");

      // Reset validation states
      document.querySelectorAll('.input-error, .input-success').forEach(el => {
        el.classList.remove('input-error', 'input-success');
      });
      document.querySelectorAll('.error-message').forEach(el => {
        el.style.display = 'none';
      });

      const modalBox = document.getElementById("modalBox");
      modalBox.className = modalBox.className.replace(/hover:ring-\w+-400.*? /, "");
      modalBox.classList.add("hover:ring-blue-400", "hover:shadow-[0_0_30px_rgba(59,130,246,0.6)]");
      document.getElementById("teacherModal").classList.remove("hidden");
    }

    function openEditModal(data) {
      console.log("Editing teacher data:", data);

      document.getElementById("modalTitle").innerText = "✏️ Edit Teacher";
      document.getElementById("formAction").value = "edit";
      document.getElementById("teacher_id").value = data.id;  // Changed from data.teacher_id
      document.getElementById("full_name").value = data.full_name;
      document.getElementById("address").value = data.address;
      document.getElementById("phone").value = data.phone;
      document.getElementById("email").value = data.email;
      document.getElementById("authFields").classList.add("hidden");

      // Reset validation states
      document.querySelectorAll('.input-error, .input-success').forEach(el => {
        el.classList.remove('input-error', 'input-success');
      });
      document.querySelectorAll('.error-message').forEach(el => {
        el.style.display = 'none';
      });

      const modalBox = document.getElementById("modalBox");
      modalBox.className = modalBox.className.replace(/hover:ring-\w+-400.*? /, "");
      modalBox.classList.add("hover:ring-green-400", "hover:shadow-[0_0_30px_rgba(34,197,94,0.6)]");
      document.getElementById("teacherModal").classList.remove("hidden");
    }

    function openEditModal(data) {
      console.log("Edit data received:", data); // Debug line

      document.getElementById("modalTitle").innerText = "✏️ Edit Teacher";
      document.getElementById("formAction").value = "edit";
      document.getElementById("teacher_id").value = data.id;
      document.getElementById("full_name").value = data.full_name;
      document.getElementById("address").value = data.address;
      document.getElementById("phone").value = data.phone;
      document.getElementById("email").value = data.email;

      // Hide auth fields for edit
      document.getElementById("authFields").classList.add("hidden");

      // Reset validation states
      document.querySelectorAll('.input-error, .input-success').forEach(el => {
        el.classList.remove('input-error', 'input-success');
      });
      document.querySelectorAll('.error-message').forEach(el => {
        el.style.display = 'none';
      });

      // Set modal styling
      const modalBox = document.getElementById("modalBox");
      modalBox.className = modalBox.className.replace(/hover:ring-\w+-400.*? /, "");
      modalBox.classList.add("hover:ring-green-400", "hover:shadow-[0_0_30px_rgba(34,197,94,0.6)]");

      // Show modal
      document.getElementById("teacherModal").classList.remove("hidden");
    }
  </script>
  <script src="../partials/algorithms.js"></script>
</body>

</html>