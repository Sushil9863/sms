<?php
include '../partials/dbconnect.php';
include '../partials/algorithms.php';

// Authentication check
if (!isset($_SESSION['username']) || $_SESSION['user_type'] !== 'superadmin') {
    header("Location: index.php");
    exit;
}

class SchoolManager {
    private $conn;
    private $errors = [];
    private $editErrors = [];

    public function __construct($conn) {
        $this->conn = $conn;
    }

public function handleDelete($schoolId) {
    $adminUsername = null;
    $userId = null;
    $dbUsername = null;
    $this->conn->begin_transaction();
    try {
        // 1. Verify school exists and get admin username
        $schoolStmt = $this->conn->prepare("SELECT admin_name FROM schools WHERE id = ? FOR UPDATE");
        $schoolStmt->bind_param("i", $schoolId);
        $schoolStmt->execute();
        $schoolStmt->bind_result($adminUsername);
        
        if (!$schoolStmt->fetch()) {
            $schoolStmt->close();
            throw new Exception("School not found with ID $schoolId");
        }
        $schoolStmt->close();

        if (empty($adminUsername)) {
            throw new Exception("No admin username associated with school $schoolId");
        }

        // 2. Get full user details with locking
        $userStmt = $this->conn->prepare("SELECT id, username FROM users WHERE BINARY username = ? AND type = 'admin' FOR UPDATE");
        $userStmt->bind_param("s", $adminUsername);
        $userStmt->execute();
        $userStmt->bind_result($userId, $dbUsername);
        
        if (!$userStmt->fetch()) {
            $userStmt->close();
            throw new Exception("Admin user '$adminUsername' not found in users table");
        }
        $userStmt->close();

        // 3. Disable foreign key checks temporarily
        $this->conn->query("SET FOREIGN_KEY_CHECKS = 0");

        // 4. Delete from all dependent tables (add more if needed)
        $tablesToClean = ['login_logs', 'teachers', 'teacher_subjects', 'user_sessions'];
        foreach ($tablesToClean as $table) {
            try {
                $cleanStmt = $this->conn->prepare("DELETE FROM $table WHERE user_id = ?");
                $cleanStmt->bind_param("i", $userId);
                $cleanStmt->execute();
                $cleanStmt->close();
            } catch (Exception $e) {
                // Table might not exist or have different column name - continue
                error_log("Notice: Could not clean table $table - " . $e->getMessage());
            }
        }

        // 5. Delete the school
        $delSchool = $this->conn->prepare("DELETE FROM schools WHERE id = ?");
        $delSchool->bind_param("i", $schoolId);
        $delSchool->execute();
        $schoolDeleted = $delSchool->affected_rows;
        $delSchool->close();

        // 6. Delete the admin user
        $delUser = $this->conn->prepare("DELETE FROM users WHERE id = ?");
        $delUser->bind_param("i", $userId);
        $delUser->execute();
        $userDeleted = $delUser->affected_rows;
        $delUser->close();

        // 7. Re-enable foreign key checks
        $this->conn->query("SET FOREIGN_KEY_CHECKS = 1");

        // 8. Verify results
        if ($schoolDeleted > 0 && $userDeleted > 0) {
            $this->conn->commit();
            return null; // Success
        } else {
            throw new Exception(sprintf(
                "Deletion incomplete. School: %d, Admin: %d. Possible causes:\n".
                "- Remaining foreign key constraints\n".
                "- Table permissions\n".
                "- Database triggers preventing deletion",
                $schoolDeleted,
                $userDeleted
            ));
        }
    } catch (Exception $e) {
        $this->conn->rollback();
        $this->conn->query("SET FOREIGN_KEY_CHECKS = 1"); // Ensure re-enable if error
        
        // Enhanced diagnostic logging
        error_log("Deletion Error for school $schoolId: " . $e->getMessage());
        error_log("Admin username: " . ($adminUsername ?? 'null'));
        error_log("User ID: " . ($userId ?? 'null'));
        
        return "Error: " . $e->getMessage();
    }
}

    public function validateSchoolData($data, $isEdit = false) {
        $errors = [];
        $prefix = $isEdit ? 'edit_' : '';

        if (strlen($data[$prefix.'school_name']) < 3) {
            $errors[$prefix.'school_name'] = "School name must be at least 3 characters.";
        }
        if (strlen($data[$prefix.'address']) < 3) {
            $errors[$prefix.'address'] = "Address must be at least 3 characters.";
        }
        if (!preg_match('/^(?:97\d{8}|98\d{8}|0\d{6,8})$/', $data[$prefix.'phone'])) {
            $errors[$prefix.'phone'] = "Phone must be a valid mobile (97/98) or landline (0xxxxxxx) number.";
        }
        if (!filter_var($data[$prefix.'email'], FILTER_VALIDATE_EMAIL) || 
            !preg_match('/^[a-zA-Z0-9._%+-]+@[a-zA-Z][a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/', $data[$prefix.'email'])) {
            $errors[$prefix.'email'] = "Email must be a valid format.";
        }
        if (strlen($data[$prefix.'admin_name']) < 3) {
            $errors[$prefix.'admin_name'] = "Admin username must be at least 3 characters.";
        }
        if (!$isEdit && strlen($data['admin_password']) < 3) {
            $errors['admin_password'] = "Password must be at least 3 characters.";
        }

        return $errors;
    }

    public function addSchool($data) {
        $errors = $this->validateSchoolData($data);
        if (!empty($errors)) {
            $this->errors = $errors;
            return false;
        }

        $adminPassword = custom_password_hash($data['admin_password']);
        $this->conn->begin_transaction();
        try {
            $stmt = $this->conn->prepare("INSERT INTO schools (name, address, phone, email, admin_name, admin_password) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->bind_param("ssssss", $data['school_name'], $data['address'], $data['phone'], $data['email'], $data['admin_name'], $adminPassword);
            $stmt->execute();
            $schoolId = $this->conn->insert_id;
            $stmt->close();

            $stmt2 = $this->conn->prepare("INSERT INTO users (school_id, username, type, password, email) VALUES (?, ?, 'admin', ?, ?)");
            $stmt2->bind_param("isss", $schoolId, $data['admin_name'], $adminPassword, $data['email']);
            $stmt2->execute();
            $stmt2->close();

            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            $this->conn->rollback();
            $this->errors['general'] = "Error: " . $e->getMessage();
            return false;
        }
    }

    public function updateSchool($data) {
        $errors = $this->validateSchoolData($data, true);
        if (!empty($errors)) {
            $this->editErrors = $errors;
            return false;
        }

        try {
            $this->conn->begin_transaction();

            $stmt = $this->conn->prepare("UPDATE schools SET name=?, address=?, phone=?, email=?, admin_name=? WHERE id=?");
            $stmt->bind_param("sssssi", $data['edit_school_name'], $data['edit_address'], $data['edit_phone'], $data['edit_email'], $data['edit_admin_name'], $data['edit_school_id']);
            $stmt->execute();
            $stmt->close();

            $stmt2 = $this->conn->prepare("UPDATE users SET username=?, email=? WHERE school_id=? AND type='admin'");
            $stmt2->bind_param("ssi", $data['edit_admin_name'], $data['edit_email'], $data['edit_school_id']);
            $stmt2->execute();
            $stmt2->close();

            $this->conn->commit();
            return true;
        } catch (Exception $e) {
            $this->conn->rollback();
            $this->editErrors['general'] = "Error updating school: " . $e->getMessage();
            return false;
        }
    }

    public function getAllSchools() {
        return $this->conn->query("SELECT * FROM schools ORDER BY id DESC");
    }

    public function getErrors() {
        return $this->errors;
    }

    public function getEditErrors() {
        return $this->editErrors;
    }
}

class SchoolView {
    private $schoolManager;
    private $postData;

    public function __construct(SchoolManager $schoolManager, $postData = []) {
        $this->schoolManager = $schoolManager;
        $this->postData = $postData;
    }

    public function render() {
        $this->renderHead();
        $this->renderMainContent();
        $this->renderAddModal();
        $this->renderEditModal();
        $this->renderScripts();
    }

    private function renderHead() {
        echo '<!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8">
            <meta name="viewport" content="width=device-width, initial-scale=1">
            <title>Manage Schools - Shikshalaya</title>
            <script src="https://cdn.tailwindcss.com"></script>
            <style>
                .glass {
                    background: rgba(255, 255, 255, 0.1);
                    backdrop-filter: blur(15px);
                    box-shadow: 0 8px 30px rgba(0, 0, 0, 0.3);
                    border: 1px solid rgba(255, 255, 255, 0.25);
                }
                .error {
                    color: #ff6b6b;
                    font-size: 0.875rem;
                    min-height: 1rem;
                    display: block;
                }
                .modalBox {
                    max-height: 80vh;
                    width: 100%;
                    max-width: 40rem;
                    overflow-y: auto;
                }
            </style>
        </head>
        <body>';
    }

    private function renderMainContent() {
        $schools = $this->schoolManager->getAllSchools();
        
        echo '<main class="p-6">
            <div class="flex justify-between items-center mb-6">
                <h1 class="text-3xl font-bold text-blue-700">🏫 Manage Schools</h1>
                <button onclick="showSchoolModal()"
                    class="px-5 py-2 bg-gradient-to-r from-blue-500 to-indigo-500 text-white font-semibold rounded-xl shadow hover:scale-105">
                    ➕ Add School
                </button>
            </div>';

        if (isset($_GET['delete_error'])) {
            echo '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                '.htmlspecialchars($_GET['delete_error']).'
            </div>';
        }

        echo '<div class="glass bg-white/30 p-6 rounded-xl shadow-xl overflow-auto">
                <table class="w-full text-left text-sm">
                    <thead>
                        <tr class="bg-blue-800 text-white">
                            <th class="py-2 px-4">ID</th>
                            <th class="py-2 px-4">School Name</th>
                            <th class="py-2 px-4">Address</th>
                            <th class="py-2 px-4">Phone</th>
                            <th class="py-2 px-4">Admin</th>
                            <th class="py-2 px-4">Action</th>
                        </tr>
                    </thead>
                    <tbody>';

        while ($row = $schools->fetch_assoc()) {
            echo '<tr class="hover:bg-blue-50">
                <td class="py-2 px-4">' . $row['id'] . '</td>
                <td class="py-2 px-4">' . htmlspecialchars($row['name']) . '</td>
                <td class="py-2 px-4">' . htmlspecialchars($row['address']) . '</td>
                <td class="py-2 px-4">' . htmlspecialchars($row['phone']) . '</td>
                <td class="py-2 px-4">' . htmlspecialchars($row['admin_name']) . '</td>
                <td class="py-2 px-4 space-x-4">
                    <button
                        onclick="openEditModal(' . $row['id'] . ', \'' . htmlspecialchars($row['name']) . '\', \'' . htmlspecialchars($row['address']) . '\', \'' . htmlspecialchars($row['phone']) . '\', \'' . htmlspecialchars($row['email']) . '\', \'' . htmlspecialchars($row['admin_name']) . '\')"
                        class="text-blue-600 font-semibold hover:underline">Edit</button>
                    <a href="school.php?delete=' . $row['id'] . '"
                        onclick="return confirm(\'Are you sure you want to delete this school?\')"
                        class="text-red-600 font-semibold hover:underline">Delete</a>
                </td>
            </tr>';
        }

        echo '</tbody></table></div></main>';
    }

    private function renderField($label, $name, $type, $value, $error, $extra = '') {
        echo '<div>
            <label class="block text-white font-medium mb-1">' . $label . '</label>
            <input type="' . $type . '" name="' . $name . '" value="' . htmlspecialchars($value) . '" ' . $extra . '
                class="w-full px-4 py-2 rounded-lg bg-white/70 border border-white placeholder-gray-600 
                focus:outline-none focus:ring-4 focus:ring-blue-500 hover:ring-2 hover:ring-blue-400 transition duration-300" />
            <span class="error">' . $error . '</span>
        </div>';
    }

    private function renderAddModal() {
        $errors = $this->schoolManager->getErrors();
        
        echo '<!-- Add Modal -->
        <div id="schoolModal" onclick="outsideClick(event)"
            class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm flex items-center justify-center z-50">
            <div class="modalBox">
                <div class="glass p-8 rounded-2xl shadow-2xl">
                    <h2 class="text-2xl font-bold text-white mb-4">➕ Add New School</h2>';
        
        if (!empty($errors['general'])) {
            echo '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                '.htmlspecialchars($errors['general']).'
            </div>';
        }
        
        echo '<form id="schoolForm" method="POST">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
        
        $this->renderField('School Name', 'school_name', 'text', $this->postData['school_name'] ?? '', $errors['school_name'] ?? '', 'required');
        $this->renderField('Address', 'address', 'text', $this->postData['address'] ?? '', $errors['address'] ?? '', 'required');
        $this->renderField('Phone', 'phone', 'text', $this->postData['phone'] ?? '', $errors['phone'] ?? '', 'required');
        $this->renderField('Email', 'email', 'email', $this->postData['email'] ?? '', $errors['email'] ?? '', 'required');
        $this->renderField('Admin Username', 'admin_name', 'text', $this->postData['admin_name'] ?? '', $errors['admin_name'] ?? '', 'required');
        $this->renderField('Admin Password', 'admin_password', 'password', '', $errors['admin_password'] ?? '', 'required');
        
        echo '</div>
                        <div class="flex justify-end space-x-4 mt-6">
                            <button type="button" onclick="hideSchoolModal()" class="px-4 py-2 rounded-lg bg-gray-300 hover:bg-gray-400">Cancel</button>
                            <button type="submit" class="px-6 py-2 rounded-lg bg-gradient-to-r from-blue-600 to-indigo-600 text-white hover:scale-105">Add</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>';
    }

    private function renderEditModal() {
        $editErrors = $this->schoolManager->getEditErrors();
        
        echo '<!-- Edit Modal -->
        <div id="editModal" onclick="outsideClickEdit(event)"
            class="hidden fixed inset-0 bg-black/50 backdrop-blur-sm flex items-center justify-center z-50">
            <div class="modalBox">
                <div class="glass p-8 rounded-2xl shadow-2xl">
                    <h2 class="text-2xl font-bold text-white mb-4">✏ Edit School</h2>';
        
        if (!empty($editErrors['general'])) {
            echo '<div class="bg-red-100 border border-red-400 text-red-700 px-4 py-3 rounded mb-4">
                '.htmlspecialchars($editErrors['general']).'
            </div>';
        }
        
        echo '<form id="editForm" method="POST">
                        <input type="hidden" name="edit_school_id" id="edit_school_id">
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">';
        
        $this->renderField('School Name', 'edit_school_name', 'text', $this->postData['edit_school_name'] ?? '', $editErrors['edit_school_name'] ?? '', 'required');
        $this->renderField('Address', 'edit_address', 'text', $this->postData['edit_address'] ?? '', $editErrors['edit_address'] ?? '', 'required');
        $this->renderField('Phone', 'edit_phone', 'text', $this->postData['edit_phone'] ?? '', $editErrors['edit_phone'] ?? '', 'required');
        $this->renderField('Email', 'edit_email', 'email', $this->postData['edit_email'] ?? '', $editErrors['edit_email'] ?? '', 'required');
        $this->renderField('Admin Username', 'edit_admin_name', 'text', $this->postData['edit_admin_name'] ?? '', $editErrors['edit_admin_name'] ?? '', 'required');
        
        echo '</div>
                        <div class="flex justify-end space-x-4 mt-6">
                            <button type="button" onclick="hideEditModal()" class="px-4 py-2 rounded-lg bg-gray-300 hover:bg-gray-400">Cancel</button>
                            <button type="submit" class="px-6 py-2 rounded-lg bg-gradient-to-r from-green-600 to-teal-600 text-white hover:scale-105">Save Changes</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>';
    }

    private function renderScripts() {
        echo '<script>
        function showSchoolModal(){ document.getElementById("schoolModal").classList.remove("hidden"); }
        function hideSchoolModal(){ document.getElementById("schoolModal").classList.add("hidden"); }
        function outsideClick(e){ if(!document.querySelector("#schoolModal .modalBox").contains(e.target)) hideSchoolModal(); }

        function openEditModal(id, name, address, phone, email, admin){
            document.getElementById("edit_school_id").value = id;
            document.querySelector("[name=\'edit_school_name\']").value = name;
            document.querySelector("[name=\'edit_address\']").value = address;
            document.querySelector("[name=\'edit_phone\']").value = phone;
            document.querySelector("[name=\'edit_email\']").value = email;
            document.querySelector("[name=\'edit_admin_name\']").value = admin;
            document.getElementById("editModal").classList.remove("hidden");
        }
        function hideEditModal(){ document.getElementById("editModal").classList.add("hidden"); }
        function outsideClickEdit(e){ if(!document.querySelector("#editModal .modalBox").contains(e.target)) hideEditModal(); }

        const phoneRegex = /^(?:97\d{8}|98\d{8}|0\d{6,8})$/;
        const emailRegex=/^[a-zA-Z0-9._%+-]+@[a-zA-Z][a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/;
        function attachValidation(formId, fields){
            const form=document.getElementById(formId);
            Object.keys(fields).forEach(name=>{
                const input=form[name];
                const errorSpan=input.nextElementSibling;
                input.addEventListener("keyup",()=>{
                    const msg=fields[name](input.value);
                    errorSpan.textContent=msg;
                });
            });
            form.addEventListener("submit",e=>{
                let valid=true;
                Object.keys(fields).forEach(name=>{
                    const input=form[name];
                    const msg=fields[name](input.value);
                    input.nextElementSibling.textContent=msg;
                    if(msg) valid=false;
                });
                if(!valid) e.preventDefault();
            });
        }
        document.addEventListener("DOMContentLoaded",()=>{
            attachValidation("schoolForm",{
                school_name:v=>v.trim().length>=3?"":"School name must be at least 3 characters.",
                address:v=>v.trim().length>=3?"":"Address must be at least 3 characters.",
                phone:v=>phoneRegex.test(v)?"":"Phone must be a valid mobile (97/98) or landline (0xxxxxxx) number.",
                email:v=>emailRegex.test(v)?"":"Must be a valid email.",
                admin_name:v=>v.trim().length>=3?"":"Admin username must be at least 3 characters.",
                admin_password:v=>v.trim().length>=3?"":"Password must be at least 3 characters."
            });
            attachValidation("editForm",{
                edit_school_name:v=>v.trim().length>=3?"":"School name must be at least 3 characters.",
                edit_address:v=>v.trim().length>=3?"":"Address must be at least 3 characters.",
                edit_phone:v=>phoneRegex.test(v)?"":"Phone must be a valid mobile (97/98) or landline (0xxxxxxx) number.",
                edit_email:v=>emailRegex.test(v)?"":"Must be a valid email.",
                edit_admin_name:v=>v.trim().length>=3?"":"Admin username must be at least 3 characters."
            });
        });
        </script>
        </body>
        </html>';
    }
}

// Instantiate and handle requests
$schoolManager = new SchoolManager($conn);

// Handle delete
if (isset($_GET['delete'])) {
    $error = $schoolManager->handleDelete(intval($_GET['delete']));
    if ($error) {
        header("Location: school.php?delete_error=" . urlencode($error));
        exit;
    } else {
        header("Location: school.php");
        exit;
    }
}

// Handle Add Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['edit_school_id'])) {
    if ($schoolManager->addSchool($_POST)) {
        header("Location: school.php");
        exit;
    }
}

// Handle Edit Form Submission
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['edit_school_id'])) {
    if ($schoolManager->updateSchool($_POST)) {
        header("Location: school.php");
        exit;
    }
}

// Render the view
$view = new SchoolView($schoolManager, $_POST);
$view->render();
?>