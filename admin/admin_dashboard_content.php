<?php
include 'check_admin.php'; // Handles session, admin check, and $school_id

class Dashboard {
    private $conn;
    private $school_id;
    private $admin_username;
    private $school_info;
    private $counts;
    private $chart_data;

    public function __construct($conn, $school_id, $admin_username = 'Admin') {
        $this->conn = $conn;
        $this->school_id = (int)$school_id;
        $this->admin_username = $admin_username ?? 'Admin'; // Fallback to 'Admin' if null
        $this->school_info = $this->fetchSchoolInfo();
        $this->counts = $this->fetchCounts();
        $this->chart_data = $this->prepareChartData();
    }

    private function fetchSchoolInfo() {
        $stmt = $this->conn->prepare("SELECT name, address FROM schools WHERE id = ?");
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc() ?? ['name' => 'Unknown School', 'address' => ''];
    }

    private function fetchCounts() {
        return [
            'teachers' => $this->getCount("SELECT COUNT(*) AS c FROM teachers WHERE school_id = ?"),
            'students' => $this->getCount("SELECT COUNT(*) AS c FROM students WHERE school_id = ?"),
            'fees' => $this->getCount("SELECT SUM(amount) AS total FROM payments WHERE school_id = ?", 'total')
        ];
    }

    private function getCount($query, $field = 'c') {
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc()[$field] ?? 0;
    }

    private function prepareChartData() {
        $data = [
            'months' => [],
            'student_data' => [],
            'payment_data' => [],
            'class_labels' => [],
            'class_counts' => []
        ];

        // Last 6 months data
        for ($i = 5; $i >= 0; $i--) {
            $monthLabel = date("M", strtotime("-$i month"));
            $data['months'][] = $monthLabel;

            $monthStart = date("Y-m-01 00:00:00", strtotime("-$i month"));
            $monthEnd = date("Y-m-t 23:59:59", strtotime("-$i month"));

            // Students admitted this month
            $query = "SELECT COUNT(*) AS c FROM students WHERE school_id = ? AND admitted_at BETWEEN ? AND ?";
            $data['student_data'][] = $this->getCountWithParams($query, [$this->school_id, $monthStart, $monthEnd]);

            // Payments collected this month
            $query = "SELECT SUM(amount) AS total FROM payments WHERE school_id = ?";
            $data['payment_data'][] = $this->getCountWithParams($query, [$this->school_id], 'total');
        }

        // Class distribution
        $query = "SELECT c.grade AS class_name, COUNT(s.id) AS c 
                  FROM students s JOIN classes c ON s.class_id = c.id 
                  WHERE s.school_id = ? GROUP BY c.grade ORDER BY c.grade ASC";
        
        $stmt = $this->conn->prepare($query);
        $stmt->bind_param("i", $this->school_id);
        $stmt->execute();
        $result = $stmt->get_result();

        while ($row = $result->fetch_assoc()) {
            $data['class_labels'][] = $row['class_name'];
            $data['class_counts'][] = $row['c'];
        }

        return $data;
    }

    private function getCountWithParams($query, $params, $field = 'c') {
        $stmt = $this->conn->prepare($query);
        $types = str_repeat('s', count($params));
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        return $result->fetch_assoc()[$field] ?? 0;
    }

    private function safeHtml($value, $default = '') {
        return htmlspecialchars($value ?? $default, ENT_QUOTES, 'UTF-8');
    }

    public function render() {
        ?>
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="UTF-8" />
            <title>School Admin Dashboard</title>
            <script src="https://cdn.tailwindcss.com"></script>
            <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
        </head>
        <body class="bg-gradient-to-tr from-blue-50 to-indigo-100 font-sans min-h-screen">
            <div class="max-w-7xl mx-auto p-6">
                <!-- Header -->
                <header class="mb-10 text-center">
                    <h1 class="text-5xl font-extrabold text-indigo-900 drop-shadow-md">
                        <?= $this->safeHtml($this->school_info['name'], 'School Name') ?>
                    </h1>
                    <?php if (!empty($this->school_info['address'])): ?>
                        <p class="text-indigo-700 text-lg mt-1 font-semibold"><?= $this->safeHtml($this->school_info['address']) ?></p>
                    <?php endif; ?>
                    <p class="mt-6 text-xl text-gray-700">
                        Welcome back, <span class="text-blue-700 font-semibold"><?= $this->safeHtml($this->admin_username, 'Admin') ?></span> 👋
                    </p>
                    <div class="mt-2 text-gray-500 text-sm" id="current-date"></div>
                </header>

                <!-- Stats Cards -->
                <section class="grid grid-cols-1 sm:grid-cols-3 gap-8 mb-10">
                    <div class="bg-white rounded-xl shadow-lg p-6 hover:shadow-xl transition-shadow">
                        <p class="text-gray-500 uppercase font-semibold tracking-wide">Total Teachers</p>
                        <p class="text-4xl font-bold text-green-600 mt-2"><?= $this->counts['teachers'] ?></p>
                        <p class="mt-2 text-sm text-green-700">Active educators in your school</p>
                    </div>

                    <div class="bg-white rounded-xl shadow-lg p-6 hover:shadow-xl transition-shadow">
                        <p class="text-gray-500 uppercase font-semibold tracking-wide">Total Students</p>
                        <p class="text-4xl font-bold text-purple-600 mt-2"><?= $this->counts['students'] ?></p>
                        <p class="mt-2 text-sm text-purple-700">Learners currently enrolled</p>
                    </div>

                    <div class="bg-white rounded-xl shadow-lg p-6 hover:shadow-xl transition-shadow">
                        <p class="text-gray-500 uppercase font-semibold tracking-wide">Fees Collected</p>
                        <p class="text-4xl font-bold text-yellow-600 mt-2">Rs. <?= number_format($this->counts['fees']) ?></p>
                        <p class="mt-2 text-sm text-yellow-700">Total fees received to date</p>
                    </div>
                </section>

                <!-- Charts Section -->
                <section class="grid grid-cols-1 lg:grid-cols-2 gap-10">
                    <div class="bg-white rounded-xl shadow-lg p-6">
                        <h2 class="text-xl font-semibold mb-6 text-gray-800">Enrollment & Payments (Last 6 Months)</h2>
                        <canvas id="enrollmentChart" class="w-full"></canvas>
                    </div>

                    <div class="bg-white rounded-xl shadow-lg p-6">
                        <h2 class="text-xl font-semibold mb-6 text-gray-800">Students by Grade</h2>
                        <canvas id="classChart" class="w-full"></canvas>
                    </div>
                </section>
            </div>

            <script>
                // Current Date Display
                const dateSpan = document.getElementById('current-date');
                const today = new Date();
                const options = { year: 'numeric', month: 'long', day: 'numeric' };
                dateSpan.textContent = `📅 ${today.toLocaleDateString('en-US', options)}`;

                // Enrollment & Payments Chart
                const ctx1 = document.getElementById('enrollmentChart').getContext('2d');
                new Chart(ctx1, {
                    type: 'bar',
                    data: {
                        labels: <?= json_encode($this->chart_data['months']) ?>,
                        datasets: [
                            {
                                label: 'Students Enrolled',
                                data: <?= json_encode($this->chart_data['student_data']) ?>,
                                backgroundColor: '#3B82F6',
                                yAxisID: 'yStudents'
                            },
                            {
                                label: 'Fees Collected (Rs.)',
                                data: <?= json_encode($this->chart_data['payment_data']) ?>,
                                backgroundColor: '#F59E0B',
                                yAxisID: 'yFees'
                            }
                        ]
                    },
                    options: {
                        responsive: true,
                        interaction: { mode: 'index', intersect: false },
                        scales: {
                            yStudents: {
                                type: 'linear',
                                position: 'left',
                                beginAtZero: true,
                                ticks: { precision: 0 }
                            },
                            yFees: {
                                type: 'linear',
                                position: 'right',
                                beginAtZero: true,
                                grid: { drawOnChartArea: false }
                            }
                        },
                        plugins: {
                            legend: { position: 'top' },
                            tooltip: { enabled: true }
                        }
                    }
                });

                // Students by Grade Donut Chart
                const ctx2 = document.getElementById('classChart').getContext('2d');
                new Chart(ctx2, {
                    type: 'doughnut',
                    data: {
                        labels: <?= json_encode($this->chart_data['class_labels']) ?>,
                        datasets: [{
                            data: <?= json_encode($this->chart_data['class_counts']) ?>,
                            backgroundColor: ['#3B82F6', '#10B981', '#F59E0B', '#EF4444', '#6366F1', '#DC2626']
                        }]
                    },
                    options: {
                        responsive: true,
                        plugins: { legend: { position: 'bottom' } }
                    }
                });
            </script>

            <?php include '../partials/footer.php'; ?>
        </body>
        </html>
        <?php
    }
}

// Usage with proper null checks
$admin_username = $_SESSION['username'] ?? null;
$dashboard = new Dashboard($conn, $school_id, $admin_username);
$dashboard->render();
?>