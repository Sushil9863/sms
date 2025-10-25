<?php
include '../partials/dbconnect.php';

// Start session if not already
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

class TeacherDashboard
{
    private $conn;
    private $teacher;
    private $assignedSubjects;
    private $examsByClass;

    public function __construct($conn)
    {
        $this->conn = $conn;
        $this->checkTeacherSession();
        $this->loadTeacherData();
        $this->loadAssignedSubjects();
        $this->loadExams();
    }

    private function checkTeacherSession()
    {
        if (!isset($_SESSION['username']) || $_SESSION['user_type'] !== 'teacher') {
            header("Location: ../index.php");
            exit;
        }
    }

    private function loadTeacherData()
    {
        $teacher_username = $_SESSION['username'];
        $stmt = $this->conn->prepare("SELECT id, full_name, school_id FROM teachers WHERE username = ?");
        $stmt->bind_param("s", $teacher_username);
        $stmt->execute();
        $result = $stmt->get_result();
        $this->teacher = $result->fetch_assoc();

        if (!$this->teacher) {
            die("Teacher not found.");
        }
    }

    private function loadAssignedSubjects()
    {
        $stmt = $this->conn->prepare("
            SELECT 
                c.id AS class_id, c.grade, c.section, c.type,
                s.id AS subject_id, s.name AS subject_name
            FROM subjects s
            JOIN classes c ON s.class_id = c.id
            WHERE s.teacher_id = ? AND c.school_id = ?
            ORDER BY c.grade ASC, c.section ASC, s.name ASC
        ");
        $stmt->bind_param("ii", $this->teacher['id'], $this->teacher['school_id']);
        $stmt->execute();
        $this->assignedSubjects = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    }

private function loadExams()
{
    $this->examsByClass = [];

    if (empty($this->assignedSubjects)) {
        return;
    }

    $classIds = array_unique(array_column($this->assignedSubjects, 'class_id'));
    
    // Load all relevant exams in one query
    $placeholders = implode(',', array_fill(0, count($classIds), '?'));
    $types = str_repeat('i', count($classIds)) . 'i';

    // Corrected SQL with proper parentheses
    $sql = "SELECT e.* FROM exams e
            WHERE (e.class_id IN ($placeholders) OR e.class_id IS NULL)
            AND e.school_id = ?
            ORDER BY e.created_at DESC";

    $stmt = $this->conn->prepare($sql);
    $params = array_merge($classIds, [$this->teacher['school_id']]);
    $stmt->bind_param($types, ...$params);
    $stmt->execute();
    $allExams = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

    // Organize exams by class
    foreach ($allExams as $exam) {
        if ($exam['class_id'] === null) {
            // Global exam - add to all classes
            foreach ($classIds as $classId) {
                $this->examsByClass[$classId][] = $exam;
            }
        } else {
            // Class-specific exam
            $this->examsByClass[$exam['class_id']][] = $exam;
        }
    }

    // Remove duplicate exams
    foreach ($this->examsByClass as &$exams) {
        $uniqueExams = [];
        $seenIds = [];
        foreach ($exams as $exam) {
            if (!in_array($exam['id'], $seenIds)) {
                $seenIds[] = $exam['id'];
                $uniqueExams[] = $exam;
            }
        }
        $exams = $uniqueExams;
    }
}

    public function getTeacherName()
    {
        return htmlspecialchars($this->teacher['full_name']);
    }

    public function hasAssignedSubjects()
    {
        return !empty($this->assignedSubjects);
    }

    public function getSubjectsByClass()
    {
        $subjectsByClass = [];
        foreach ($this->assignedSubjects as $row) {
            $subjectsByClass[$row['class_id']][] = $row;
        }
        return $subjectsByClass;
    }

    public function getExamsForClass($classId)
    {
        return $this->examsByClass[$classId] ?? [];
    }
}

// Initialize the dashboard
$dashboard = new TeacherDashboard($conn);
?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8" />
    <title>Teacher Exams & Marks Entry</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>

<body class="bg-gray-100 min-h-screen p-6">
    <div class="max-w-6xl mx-auto bg-white p-6 rounded-lg shadow space-y-8 mt-6">
        <h1 class="text-3xl font-bold text-gray-800">👨‍🏫 Welcome, <?= $dashboard->getTeacherName() ?></h1>
        <h2 class="text-xl font-semibold text-gray-700">Your Assigned Classes, Subjects & Exams</h2>

        <?php if (!$dashboard->hasAssignedSubjects()): ?>
            <p class="text-gray-600 mt-4">You are not assigned to any classes or subjects.</p>
        <?php else: ?>
            <?php foreach ($dashboard->getSubjectsByClass() as $class_id => $subjects): ?>
                <?php
                $classInfo = $subjects[0]; // contains grade, section, type
                $exams = $dashboard->getExamsForClass($class_id);
                ?>
                <div class="border rounded-lg shadow p-4 bg-gray-50">
                    <h3 class="text-xl font-semibold text-blue-800 mb-2">
                        Grade <?= htmlspecialchars($classInfo['grade']) ?> - <?= htmlspecialchars($classInfo['section']) ?>
                        (<?= htmlspecialchars($classInfo['type']) ?>)
                    </h3>

                    <p class="font-semibold mb-2">Subjects assigned to you in this class:</p>
                    <ul class="mb-4 list-disc list-inside">
                        <?php foreach ($subjects as $sub): ?>
                            <li><?= htmlspecialchars($sub['subject_name']) ?></li>
                        <?php endforeach; ?>
                    </ul>

                    <?php if (empty($exams)): ?>
                        <p class="italic text-gray-500">No exams scheduled for this class yet.</p>
                    <?php else: ?>
                        <p class="font-semibold mb-2">Exams:</p>
                        <ul class="space-y-2">
                            <?php foreach ($exams as $exam): ?>
                                <li class="p-3 bg-white border rounded flex justify-between items-center">
                                    <div>
                                        <strong class="text-lg"><?= htmlspecialchars($exam['exam_name']) ?></strong><br />
                                        <span class="text-sm text-gray-600">
                                            Type: <?= htmlspecialchars($exam['exam_type']) ?> | Created:
                                            <?= date('M d, Y', strtotime($exam['created_at'])) ?>
                                        </span>
                                    </div>
                                    <div class="flex gap-2">
                                        <?php foreach ($subjects as $sub): ?>
                                            <button
                                                onclick="openMarksModal(<?= $exam['id'] ?>, <?= $class_id ?>, <?= $sub['subject_id'] ?>, '<?= htmlspecialchars(addslashes($sub['subject_name'])) ?>')"
                                                class="bg-green-600 text-white px-4 py-1 rounded hover:bg-green-700 text-sm whitespace-nowrap">
                                                Marks - <?= htmlspecialchars($sub['subject_name']) ?>
                                            </button>
                                        <?php endforeach; ?>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <!-- Marks Modal -->
    <div id="marksModal" class="fixed inset-0 bg-black/50 backdrop-blur-sm hidden z-50 flex items-center justify-center"
        onclick="closeMarksModal(event)">
        <div onclick="event.stopPropagation()"
            class="bg-white w-full max-w-3xl p-6 rounded-lg shadow-lg overflow-y-auto max-h-[90vh]">
            <div class="flex justify-between items-center mb-4">
                <h2 class="text-2xl font-bold text-blue-800">
                    Enter Marks for <span id="modalSubjectName"></span>
                </h2>
                <button onclick="closeMarksModal()" class="text-gray-500 text-2xl">&times;</button>
            </div>

            <p id="fullMarksDisplay" class="text-lg font-semibold text-gray-700 mb-4"></p>

            <form id="marksForm" method="POST" action="submit_marks.php">
                <input type="hidden" name="exam_id" id="modalExamId" />
                <input type="hidden" name="class_id" id="modalClassId" />
                <input type="hidden" name="subject_id" id="modalSubjectId" />

                <div id="marksStudentList" class="space-y-4 max-h-96 overflow-y-auto border p-2 rounded bg-gray-50">
                </div>

                <div class="mt-6 text-right">
                    <button type="submit" class="bg-blue-600 text-white px-6 py-2 rounded hover:bg-blue-700">✅ Submit
                        Marks</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        function openMarksModal(examId, classId, subjectId, subjectName) {
            document.getElementById('modalExamId').value = examId;
            document.getElementById('modalClassId').value = classId;
            document.getElementById('modalSubjectId').value = subjectId;
            document.getElementById('modalSubjectName').textContent = subjectName;

            const listContainer = document.getElementById('marksStudentList');
            const fullMarksDisplay = document.getElementById('fullMarksDisplay');

            listContainer.innerHTML = '<div class="text-center py-4">Loading students...</div>';
            fullMarksDisplay.textContent = '';

            fetch(`get_students_for_marks.php?class_id=${classId}&exam_id=${examId}&subject_id=${subjectId}`)
                .then(res => {
                    // First check if the response is JSON
                    const contentType = res.headers.get('content-type');
                    if (!contentType || !contentType.includes('application/json')) {
                        return res.text().then(text => {
                            throw new Error(`Expected JSON but got: ${text.substring(0, 100)}...`);
                        });
                    }
                    return res.json();
                })
                .then(data => {
                    if (!data.success) {
                        throw new Error(data.error || 'Unknown error occurred');
                    }

                    if (data.full_marks) {
                        fullMarksDisplay.textContent = `Full Marks: ${data.full_marks}`;
                    }

                    if (!data.students || data.students.length === 0) {
                        listContainer.innerHTML = '<p class="text-red-500 py-4">No students found for this class.</p>';
                        return;
                    }

                    listContainer.innerHTML = '';
                    data.students.forEach(student => {
                        const div = document.createElement('div');
                        div.className = 'flex items-center gap-4 py-2';
                        div.innerHTML = `
                    <input type="hidden" name="student_id[]" value="${student.id}" />
                    <label class="w-1/2 font-medium text-gray-700">${student.full_name}</label>
                    <input type="number" name="marks[]" value="${student.marks ?? ''}" 
                        min="0" max="${data.full_marks ?? 100}" step="0.01"
                        placeholder="Enter marks" required 
                        class="w-1/2 px-3 py-2 border rounded" />
                `;
                        listContainer.appendChild(div);
                    });
                })
                .catch(err => {
                    console.error('Error:', err);
                    listContainer.innerHTML = `
                <div class="bg-red-50 border-l-4 border-red-500 p-4">
                    <div class="flex">
                        <div class="flex-shrink-0">
                            <svg class="h-5 w-5 text-red-500" viewBox="0 0 20 20" fill="currentColor">
                                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zM8.707 7.293a1 1 0 00-1.414 1.414L8.586 10l-1.293 1.293a1 1 0 101.414 1.414L10 11.414l1.293 1.293a1 1 0 001.414-1.414L11.414 10l1.293-1.293a1 1 0 00-1.414-1.414L10 8.586 8.707 7.293z" clip-rule="evenodd" />
                            </svg>
                        </div>
                        <div class="ml-3">
                            <p class="text-sm text-red-700">
                                Failed to load students: ${err.message}
                            </p>
                        </div>
                    </div>
                </div>
            `;
                });

            document.getElementById('marksModal').classList.remove('hidden');
        }
        function closeMarksModal(e) {
            if (!e || e.target.id === 'marksModal') {
                document.getElementById('marksModal').classList.add('hidden');
            }
        }
    </script>
</body>

</html>