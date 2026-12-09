<?php
require_once __DIR__.'/../includes/stays.php';
require_once '../config/db.php';
require_once '../includes/auth.php';
requireLogin(); requireAdmin();
require_once __DIR__.'/../includes/admin_operations.php';

// Ensure the recent exports table exists
$pdo->exec("
CREATE TABLE IF NOT EXISTS reserva_report_exports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    report_type VARCHAR(50) NOT NULL,
    report_name VARCHAR(100) NOT NULL,
    date_range_label VARCHAR(100) NOT NULL,
    filter_summary TEXT NULL,
    format VARCHAR(10) NOT NULL DEFAULT 'csv',
    record_count INT NOT NULL DEFAULT 0,
    file_name VARCHAR(255) NOT NULL,
    params_json TEXT NULL,
    generated_by VARCHAR(100) NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
");

// ---------------------------------------------------------
// REPORT DEFINITIONS & COLUMN REGISTRY
// ---------------------------------------------------------
function getReportDefinitions() {
    return [
        'reservations' => [
            'name' => 'Reservations Report',
            'desc' => 'Guest bookings, stay dates, room details, payment status, and reservation status.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => 'r.check_in',
            'has_date' => true,
            'default_cols' => ['booking_id','guest_name','room_number','room_type','check_in','check_out','nights','res_status','payment_status','total_amount'],
            'all_cols' => [
                'booking_id' => 'Booking ID',
                'guest_name' => 'Guest Name',
                'guest_email' => 'Email',
                'guest_phone' => 'Phone',
                'room_number' => 'Room',
                'room_type' => 'Room Type',
                'check_in' => 'Check-in',
                'check_out' => 'Check-out',
                'nights' => 'Duration',
                'adults' => 'Adults',
                'children' => 'Children',
                'res_status' => 'Reservation Status',
                'payment_status' => 'Payment Status',
                'total_amount' => 'Total Amount',
                'booking_source' => 'Booking Source',
                'created_at' => 'Created Date'
            ]
        ],
        'payments' => [
            'name' => 'Payments Report',
            'desc' => 'Financial transaction logs, amounts, methods, reference IDs, and payment verification statuses.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => 'p.payment_date',
            'has_date' => true,
            'default_cols' => ['transaction_id','reservation_id','guest_name','room_number','amount','payment_method','payment_status','payment_date'],
            'all_cols' => [
                'transaction_id' => 'Transaction ID',
                'reservation_id' => 'Reservation ID',
                'guest_name' => 'Guest Name',
                'room_number' => 'Room',
                'amount' => 'Amount',
                'payment_method' => 'Payment Method',
                'payment_status' => 'Payment Status',
                'payment_date' => 'Payment Date',
                'reference_id' => 'Reference ID'
            ]
        ],
        'inventory' => [
            'name' => 'Room Availability Report',
            'desc' => 'Live room inventory status, capacities, housekeeping status, base rates, and assigned guests.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => null,
            'has_date' => false,
            'default_cols' => ['room_number','room_type','floor','capacity','price_per_night','room_status','housekeeping_status','current_guest','next_reservation'],
            'all_cols' => [
                'room_number' => 'Room No.',
                'room_type' => 'Room Type',
                'floor' => 'Floor',
                'capacity' => 'Capacity',
                'price_per_night' => 'Base Price',
                'room_status' => 'Room Status',
                'housekeeping_status' => 'Housekeeping Status',
                'current_guest' => 'Current Guest',
                'next_reservation' => 'Next Reservation'
            ]
        ],
        'refunds' => [
            'name' => 'Refunds Report',
            'desc' => 'Refund requests log, original transactions, reason codes, approvals, and processed timestamps.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => 'rf.requested_at',
            'has_date' => true,
            'default_cols' => ['refund_id','reservation_id','guest_name','payment_method','refund_amount','reason','refund_status','requested_at'],
            'all_cols' => [
                'refund_id' => 'Refund ID',
                'reservation_id' => 'Reservation ID',
                'guest_name' => 'Guest Name',
                'payment_method' => 'Payment Method',
                'refund_amount' => 'Refund Amount',
                'reason' => 'Reason',
                'refund_status' => 'Status',
                'requested_at' => 'Requested Date',
                'processed_at' => 'Processed Date',
                'processed_by' => 'Processed By'
            ]
        ],
        'housekeeping' => [
            'name' => 'Housekeeping Report',
            'desc' => 'Room turnover logs, cleanliness states, assigned housekeepers, and turnaround notes.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => null,
            'has_date' => false,
            'default_cols' => ['room_number','room_type','floor','housekeeping_status','room_status','assigned_staff','last_updated'],
            'all_cols' => [
                'room_number' => 'Room',
                'room_type' => 'Room Type',
                'floor' => 'Floor',
                'housekeeping_status' => 'Housekeeping Status',
                'room_status' => 'Room Status',
                'assigned_staff' => 'Assigned Staff',
                'last_updated' => 'Last Updated',
                'notes' => 'Notes'
            ]
        ],
        'guest_requests' => [
            'name' => 'Guest Requests Report',
            'desc' => 'Service desk requests, department routing, priorities, target SLAs, and fulfillment status.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => 'gr.created_at',
            'has_date' => true,
            'default_cols' => ['request_id','room_number','guest_name','department','request_type','priority','request_status','submitted_at'],
            'all_cols' => [
                'request_id' => 'Request ID',
                'room_number' => 'Room',
                'guest_name' => 'Guest Name',
                'department' => 'Department',
                'request_type' => 'Request Type',
                'title' => 'Title / Description',
                'priority' => 'Priority',
                'request_status' => 'Status',
                'target_response_mins' => 'Target Time (Mins)',
                'submitted_at' => 'Submitted Date',
                'completed_at' => 'Completed Date'
            ]
        ],
        'addons' => [
            'name' => 'Add-ons Report',
            'desc' => 'Amenity sales volume, remaining inventory stock, category distribution, and revenue generated.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => null,
            'has_date' => false,
            'default_cols' => ['addon_name','category','price','price_unit','stock_quantity','is_available','total_ordered','total_revenue'],
            'all_cols' => [
                'addon_name' => 'Add-on Name',
                'category' => 'Category',
                'price' => 'Price',
                'price_unit' => 'Charging Unit',
                'stock_quantity' => 'Remaining Stock',
                'is_available' => 'Availability Status',
                'total_ordered' => 'Times Ordered',
                'total_revenue' => 'Total Revenue'
            ]
        ],
        'promotions' => [
            'name' => 'Promotions Report',
            'desc' => 'Discount codes, discount values, validity periods, redemption counts, and revenue attribution.',
            'formats' => ['CSV', 'PDF'],
            'date_col' => null,
            'has_date' => false,
            'default_cols' => ['code','promo_name','discount_type','discount_value','start_date','end_date','used_count','status','total_discount_given','booking_revenue'],
            'all_cols' => [
                'code' => 'Promo Code',
                'promo_name' => 'Promotion Name',
                'discount_type' => 'Discount Type',
                'discount_value' => 'Discount Value',
                'start_date' => 'Start Date',
                'end_date' => 'End Date',
                'usage_limit' => 'Usage Limit',
                'used_count' => 'Times Used',
                'min_spend' => 'Min. Spend',
                'status' => 'Status',
                'total_discount_given' => 'Discount Given',
                'booking_revenue' => 'Associated Revenue'
            ]
        ]
    ];
}

// ---------------------------------------------------------
// QUERY BUILDER & DATA FETCHER
// ---------------------------------------------------------
function executeReportQuery($pdo, $reportType, $params = []) {
    $defs = getReportDefinitions();
    if (!isset($defs[$reportType])) {
        throw new Exception("Unknown report type: " . htmlspecialchars($reportType));
    }
    $def = $defs[$reportType];

    $where = ["1=1"];
    $bindings = [];
    $filterDescriptions = [];

    // Date range
    $startDate = trim($params['start_date'] ?? '');
    $endDate = trim($params['end_date'] ?? '');
    $dateLabel = "All Time";

    if ($def['has_date'] && !empty($def['date_col'])) {
        $col = $def['date_col'];
        if (!empty($startDate) && !empty($endDate)) {
            $where[] = "DATE($col) BETWEEN ? AND ?";
            $bindings[] = $startDate;
            $bindings[] = $endDate;
            $dateLabel = date('M d, Y', strtotime($startDate)) . ' – ' . date('M d, Y', strtotime($endDate));
        } elseif (!empty($startDate)) {
            $where[] = "DATE($col) >= ?";
            $bindings[] = $startDate;
            $dateLabel = 'From ' . date('M d, Y', strtotime($startDate));
        } elseif (!empty($endDate)) {
            $where[] = "DATE($col) <= ?";
            $bindings[] = $endDate;
            $dateLabel = 'Until ' . date('M d, Y', strtotime($endDate));
        }
    } else {
        $dateLabel = "Current Snapshot";
    }

    $summaryMetric = "";
    $sql = "";

    switch ($reportType) {
        case 'reservations':
            if (!empty($params['room_type']) && $params['room_type'] !== 'all') {
                $where[] = "rm.room_type = ?";
                $bindings[] = $params['room_type'];
                $filterDescriptions[] = "Room: " . $params['room_type'];
            }
            if (!empty($params['res_status']) && $params['res_status'] !== 'all') {
                $where[] = "r.status = ?";
                $bindings[] = $params['res_status'];
                $filterDescriptions[] = "Status: " . ucfirst($params['res_status']);
            }
            if (!empty($params['payment_status']) && $params['payment_status'] !== 'all') {
                $where[] = "r.payment_status = ?";
                $bindings[] = $params['payment_status'];
                $filterDescriptions[] = "Payment: " . ucfirst($params['payment_status']);
            }
            if (!empty($params['booking_source']) && $params['booking_source'] !== 'all') {
                $where[] = "r.booking_type = ?";
                $bindings[] = $params['booking_source'];
                $filterDescriptions[] = "Source: " . ucfirst($params['booking_source']);
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT 
                    r.id AS _reservation_id,
                    CONCAT('#', LPAD(r.id, 5, '0')) AS booking_id,
                    u.name AS guest_name,
                    u.email AS guest_email,
                    u.phone AS guest_phone,
                    CONCAT('RM-', rm.room_number) AS room_number,
                    rm.room_type,
                    DATE_FORMAT(r.starts_at, '%b %d, %Y %h:%i %p') AS check_in,
                    DATE_FORMAT(r.ends_at, '%b %d, %Y %h:%i %p') AS check_out,
                    CASE WHEN r.stay_type='short' THEN CONCAT(r.duration_hours,' hours') ELSE CONCAT(DATEDIFF(r.check_out,r.check_in),' nights') END AS nights,
                    r.adults,
                    r.children,
                    r.status AS res_status,
                    r.payment_status,
                    r.total_amount,
                    r.booking_type AS booking_source,
                    DATE_FORMAT(r.created_at, '%b %d, %Y %h:%i %p') AS created_at
                FROM reserva_reservations r
                JOIN reserva_users u ON r.user_id = u.id
                JOIN reserva_rooms rm ON r.room_id = rm.id
                WHERE $whereStr
                ORDER BY r.check_in DESC
            ";
            break;

        case 'payments':
            if (!empty($params['payment_method']) && $params['payment_method'] !== 'all') {
                $where[] = "p.payment_method = ?";
                $bindings[] = $params['payment_method'];
                $filterDescriptions[] = "Method: " . $params['payment_method'];
            }
            if (!empty($params['pay_status']) && $params['pay_status'] !== 'all') {
                $where[] = "p.status = ?";
                $bindings[] = $params['pay_status'];
                $filterDescriptions[] = "Status: " . ucfirst($params['pay_status']);
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT 
                    CONCAT('TXN-', LPAD(p.id, 5, '0')) AS transaction_id,
                    CONCAT('#', LPAD(p.reservation_id, 5, '0')) AS reservation_id,
                    COALESCE(u.name, 'Direct Guest') AS guest_name,
                    COALESCE(CONCAT('RM-', rm.room_number), '-') AS room_number,
                    p.amount,
                    p.payment_method,
                    p.status AS payment_status,
                    DATE_FORMAT(p.payment_date, '%b %d, %Y %h:%i %p') AS payment_date,
                    COALESCE(p.paymongo_ref, p.invoice_id, '-') AS reference_id
                FROM reserva_payments p
                LEFT JOIN reserva_reservations r ON p.reservation_id = r.id
                LEFT JOIN reserva_users u ON r.user_id = u.id
                LEFT JOIN reserva_rooms rm ON r.room_id = rm.id
                WHERE $whereStr
                ORDER BY p.payment_date DESC
            ";
            break;

        case 'inventory':
            $snapshot=adminRoomSnapshot($pdo);$allRows=[];
            foreach($snapshot['rooms'] as $room){
                $state=$snapshot['states'][$room['id']];$status=$state['state']==='vacant'?'available':$state['state'];
                $requestedStatus=($params['room_status']??'all')==='booked'?'occupied':($params['room_status']??'all');
                if(!empty($params['room_type'])&&$params['room_type']!=='all'&&$params['room_type']!==$room['room_type'])continue;
                if($requestedStatus!=='all'&&$status!==$requestedStatus)continue;
                if(!empty($params['floor'])&&$params['floor']!=='all'&&$params['floor']!==$room['floor'])continue;
                $hk=$room['housekeeping_status'];$requestedHk=$params['hk_status']??'all';
                if($requestedHk!=='all'&&$requestedHk!==$hk&&!(in_array($requestedHk,['used','dirty'])&&in_array($hk,['used','dirty'])))continue;
                $next=$state['next'];
                $allRows[]=['room_number'=>'RM-'.$room['room_number'],'room_type'=>$room['room_type'],'floor'=>$room['floor']??'1st Floor',
                    'capacity'=>$room['capacity'].' Guests','price_per_night'=>$room['price_per_night'],'room_status'=>$status,'housekeeping_status'=>$hk,
                    'current_guest'=>$state['reservation']['guest_name']??'None','next_reservation'=>$next?($next['guest_name'].' ('.date('M d',strtotime($next['check_in'])).')'):'None'];
            }
            foreach(['room_type'=>'Type','room_status'=>'Room status','hk_status'=>'Housekeeping','floor'=>'Floor'] as $field=>$label)if(!empty($params[$field])&&$params[$field]!=='all')$filterDescriptions[]=$label.': '.$params[$field];
            break;

        case 'refunds':
            if (!empty($params['refund_status']) && $params['refund_status'] !== 'all') {
                $where[] = "rf.status = ?";
                $bindings[] = $params['refund_status'];
                $filterDescriptions[] = "Status: " . ucfirst($params['refund_status']);
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT 
                    CONCAT('REF-', LPAD(rf.id, 4, '0')) AS refund_id,
                    CONCAT('#', LPAD(rf.reservation_id, 5, '0')) AS reservation_id,
                    COALESCE(u.name, 'Guest') AS guest_name,
                    COALESCE(p.payment_method, '-') AS payment_method,
                    rf.amount AS refund_amount,
                    rf.reason,
                    rf.status AS refund_status,
                    DATE_FORMAT(rf.requested_at, '%b %d, %Y %h:%i %p') AS requested_at,
                    COALESCE(DATE_FORMAT(rf.processed_at, '%b %d, %Y %h:%i %p'), 'Pending') AS processed_at,
                    COALESCE(admin_u.name, 'Unassigned') AS processed_by
                FROM reserva_refunds rf
                LEFT JOIN reserva_reservations r ON rf.reservation_id = r.id
                LEFT JOIN reserva_users u ON r.user_id = u.id
                LEFT JOIN reserva_payments p ON rf.payment_id = p.id
                LEFT JOIN reserva_users admin_u ON rf.processed_by = admin_u.id
                WHERE $whereStr
                ORDER BY rf.requested_at DESC
            ";
            break;

        case 'housekeeping':
            if (!empty($params['hk_status']) && $params['hk_status'] !== 'all') {
                if ($params['hk_status'] === 'used' || $params['hk_status'] === 'dirty') {
                    $where[] = "rm.housekeeping_status IN ('used', 'dirty')";
                    $filterDescriptions[] = "HK Status: Used";
                } else {
                    $where[] = "rm.housekeeping_status = ?";
                    $bindings[] = $params['hk_status'];
                    $filterDescriptions[] = "HK Status: " . ucfirst($params['hk_status']);
                }
            }
            if(!empty($params['room_status'])&&$params['room_status']!=='all')$filterDescriptions[]='Room status: '.$params['room_status'];
            if (!empty($params['staff_id']) && $params['staff_id'] !== 'all') {
                $where[] = "rm.assigned_housekeeper_id = ?";
                $bindings[] = $params['staff_id'];
                $filterDescriptions[] = "Staff ID: " . $params['staff_id'];
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT rm.id AS _room_id,
                    CONCAT('RM-', rm.room_number) AS room_number,
                    rm.room_type,
                    COALESCE(rm.floor, '1st Floor') AS floor,
                    rm.housekeeping_status,
                    rm.status AS room_status,
                    COALESCE(hk_u.name, 'Unassigned Staff') AS assigned_staff,
                    COALESCE(DATE_FORMAT(hk.updated_at, '%b %d, %Y %h:%i %p'), 'Snapshot') AS last_updated,
                    COALESCE(hk.notes, 'Routine turnover check') AS notes
                FROM reserva_rooms rm
                LEFT JOIN reserva_users hk_u ON rm.assigned_housekeeper_id = hk_u.id
                LEFT JOIN (
                    SELECT room_id, MAX(id) as max_id 
                    FROM reserva_housekeeping 
                    GROUP BY room_id
                ) latest_hk ON rm.id = latest_hk.room_id
                LEFT JOIN reserva_housekeeping hk ON latest_hk.max_id = hk.id
                WHERE $whereStr
                ORDER BY rm.room_number ASC
            ";
            break;

        case 'guest_requests':
            if (!empty($params['department']) && $params['department'] !== 'all') {
                $where[] = "gr.department = ?";
                $bindings[] = $params['department'];
                $filterDescriptions[] = "Department: " . ucfirst($params['department']);
            }
            if (!empty($params['priority']) && $params['priority'] !== 'all') {
                $where[] = "gr.priority = ?";
                $bindings[] = $params['priority'];
                $filterDescriptions[] = "Priority: " . ucfirst($params['priority']);
            }
            if (!empty($params['req_status']) && $params['req_status'] !== 'all') {
                $where[] = "gr.status = ?";
                $bindings[] = $params['req_status'];
                $filterDescriptions[] = "Status: " . ucfirst($params['req_status']);
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT 
                    CONCAT('REQ-', LPAD(gr.id, 4, '0')) AS request_id,
                    COALESCE(CONCAT('RM-', rm.room_number), 'Front Desk') AS room_number,
                    COALESCE(u.name, 'Guest') AS guest_name,
                    COALESCE(gr.department, 'Operations') AS department,
                    COALESCE(gr.request_type, 'Service') AS request_type,
                    gr.title,
                    gr.priority,
                    gr.status AS request_status,
                    CONCAT(COALESCE(gr.target_response_mins, 30), ' mins') AS target_response_mins,
                    DATE_FORMAT(gr.created_at, '%b %d, %Y %h:%i %p') AS submitted_at,
                    COALESCE(DATE_FORMAT(gr.completed_at, '%b %d, %Y %h:%i %p'), 'In Progress') AS completed_at
                FROM reserva_guest_requests gr
                LEFT JOIN reserva_reservations r ON gr.reservation_id = r.id
                LEFT JOIN reserva_rooms rm ON r.room_id = rm.id
                LEFT JOIN reserva_users u ON gr.user_id = u.id
                WHERE $whereStr
                ORDER BY gr.created_at DESC
            ";
            break;

        case 'addons':
            if (!empty($params['category']) && $params['category'] !== 'all') {
                $where[] = "a.category = ?";
                $bindings[] = $params['category'];
                $filterDescriptions[] = "Category: " . $params['category'];
            }
            if (isset($params['is_available']) && $params['is_available'] !== 'all') {
                $where[] = "a.is_available = ?";
                $bindings[] = $params['is_available'];
                $filterDescriptions[] = "Availability: " . ($params['is_available'] == '1' ? 'Available' : 'Unavailable');
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT 
                    a.name AS addon_name,
                    a.category,
                    a.price,
                    COALESCE(a.price_unit, 'per item') AS price_unit,
                    a.stock_quantity,
                    IF(a.is_available = 1, 'Available', 'Unavailable') AS is_available,
                    COALESCE(SUM(ra.quantity), 0) AS total_ordered,
                    COALESCE(SUM(ra.subtotal), 0) AS total_revenue
                FROM reserva_addons a
                LEFT JOIN reserva_reservation_addons ra ON a.id = ra.addon_id
                WHERE $whereStr
                GROUP BY a.id
                ORDER BY total_revenue DESC
            ";
            break;

        case 'promotions':
            if (!empty($params['promo_status']) && $params['promo_status'] !== 'all') {
                $where[] = "p.status = ?";
                $bindings[] = $params['promo_status'];
                $filterDescriptions[] = "Status: " . ucfirst($params['promo_status']);
            }
            if (!empty($params['discount_type']) && $params['discount_type'] !== 'all') {
                $where[] = "p.discount_type = ?";
                $bindings[] = $params['discount_type'];
                $filterDescriptions[] = "Type: " . ucfirst($params['discount_type']);
            }

            $whereStr = implode(' AND ', $where);
            $sql = "
                SELECT 
                    p.code,
                    COALESCE(p.name, p.code) AS promo_name,
                    CONCAT(UCASE(SUBSTRING(p.discount_type, 1, 1)), LCASE(SUBSTRING(p.discount_type, 2))) AS discount_type,
                    IF(p.discount_type = 'percentage', CONCAT(p.discount_value, '% OFF'), CONCAT('₱', FORMAT(p.discount_value, 2), ' OFF')) AS discount_value,
                    DATE_FORMAT(p.start_date, '%b %d, %Y') AS start_date,
                    DATE_FORMAT(p.end_date, '%b %d, %Y') AS end_date,
                    IF(p.usage_limit > 0, p.usage_limit, 'Unlimited') AS usage_limit,
                    CONCAT(p.used_count, ' uses') AS used_count,
                    IF(p.min_spend > 0, CONCAT('₱', FORMAT(p.min_spend, 2)), 'None') AS min_spend,
                    p.status,
                    (
                        SELECT COALESCE(SUM(r.discount_amount), 0) 
                        FROM reserva_reservations r 
                        WHERE r.promo_code = p.code
                    ) AS total_discount_given,
                    (
                        SELECT COALESCE(SUM(r.total_amount), 0) 
                        FROM reserva_reservations r 
                        WHERE r.promo_code = p.code
                    ) AS booking_revenue
                FROM reserva_promotions p
                WHERE $whereStr
                ORDER BY p.created_at DESC
            ";
            break;
    }

    if($reportType!=='inventory'){
        $stmt=$pdo->prepare($sql);$stmt->execute($bindings);$allRows=$stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    if($reportType==='housekeeping'){
        $snapshot=adminRoomSnapshot($pdo);
        foreach($allRows as &$row){$state=$snapshot['states'][(int)($row['_room_id']??0)]??null;if($state)$row['room_status']=$state['state']==='vacant'?'available':$state['state'];}
        unset($row);
        $requested=($params['room_status']??'all')==='booked'?'occupied':($params['room_status']??'all');
        if($requested!=='all')$allRows=array_values(array_filter($allRows,fn($row)=>$row['room_status']===$requested));
    }
    $count = count($allRows);
    if ($reportType === 'reservations') {
        $totalRev = array_sum(array_column($allRows, 'total_amount'));
        $summaryMetric = "Booked revenue represented: ₱" . number_format($totalRev, 2);
    } elseif ($reportType === 'payments') {
        $totalPaid = 0;
        foreach ($allRows as $r) {
            if ($r['payment_status'] === 'paid') $totalPaid += (float)$r['amount'];
        }
        $summaryMetric = "Total Collected: ₱" . number_format($totalPaid, 2);
    } elseif ($reportType === 'refunds') {
        $totalRefund = array_sum(array_column($allRows, 'refund_amount'));
        $summaryMetric = "Total Refunds: ₱" . number_format($totalRefund, 2);
    } elseif ($reportType === 'addons') {
        $totalAddonRev = array_sum(array_column($allRows, 'total_revenue'));
        $summaryMetric = "Total Add-on Revenue: ₱" . number_format($totalAddonRev, 2);
    } elseif ($reportType === 'promotions') {
        $totalDisc = array_sum(array_column($allRows, 'total_discount_given'));
        $summaryMetric = "Discounts Granted: ₱" . number_format($totalDisc, 2);
    } elseif ($reportType === 'inventory') {
        $avail = 0;
        foreach ($allRows as $r) {
            if ($r['room_status'] === 'available') $avail++;
        }
        $summaryMetric = "Available: $avail of $count Rooms";
    } elseif ($reportType === 'housekeeping') {
        $clean = 0;
        foreach ($allRows as $r) {
            if ($r['housekeeping_status'] === 'clean') $clean++;
        }
        $summaryMetric = "Clean: $clean of $count Rooms";
    } elseif ($reportType === 'guest_requests') {
        $completed = 0;
        foreach ($allRows as $r) {
            if ($r['request_status'] === 'completed') $completed++;
        }
        $summaryMetric = "Completed: $completed of $count Requests";
    }

    $filterSummary = !empty($filterDescriptions) ? implode(' | ', $filterDescriptions) : 'All Filters Default';

    return [
        'rows' => $allRows,
        'count' => $count,
        'summary_metric' => $summaryMetric,
        'date_label' => $dateLabel,
        'filter_summary' => $filterSummary,
        'definition' => $def
    ];
}

// ---------------------------------------------------------
// ACTION: EXPORT (CSV / PRINT PDF)
// ---------------------------------------------------------
if (isset($_GET['action']) && in_array($_GET['action'], ['export', 'redownload'])) {
    $params = $_GET;

    // Handle re-download from recent exports
    if ($_GET['action'] === 'redownload' && !empty($_GET['export_id'])) {
        $exportStmt = $pdo->prepare("SELECT * FROM reserva_report_exports WHERE id = ?");
        $exportStmt->execute([$_GET['export_id']]);
        $exportRec = $exportStmt->fetch(PDO::FETCH_ASSOC);
        if ($exportRec && !empty($exportRec['params_json'])) {
            $savedParams = json_decode($exportRec['params_json'], true);
            if (is_array($savedParams)) {
                $params = array_merge($params, $savedParams);
            }
        }
    }

    $reportType = $params['report_type'] ?? 'reservations';
    $format = strtolower($params['format'] ?? 'csv');

    try {
        $reportData = executeReportQuery($pdo, $reportType, $params);
        $def = $reportData['definition'];

        // Selected columns
        $selectedCols = isset($params['columns']) ? (is_array($params['columns']) ? $params['columns'] : explode(',', $params['columns'])) : $def['default_cols'];
        $selectedCols = array_filter($selectedCols, fn($c) => isset($def['all_cols'][$c]));
        if (empty($selectedCols)) {
            $selectedCols = $def['default_cols'];
        }

        $filename = "reserva_" . $reportType . "_" . date('Ymd_His') . ".csv";

        // Log export to database
        $adminUser = $_SESSION['name'] ?? 'Administrator';
        $logStmt = $pdo->prepare("
            INSERT INTO reserva_report_exports 
            (report_type, report_name, date_range_label, filter_summary, format, record_count, file_name, params_json, generated_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        $logStmt->execute([
            $reportType,
            $def['name'],
            $reportData['date_label'],
            $reportData['filter_summary'],
            $format,
            $reportData['count'],
            $filename,
            json_encode($params),
            $adminUser
        ]);

        if ($format === 'print' || $format === 'pdf') {
            // Render Print / PDF Document Layout
            ?>
            <!DOCTYPE html>
            <html lang="en">
            <head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
                <meta charset="UTF-8">
                <title><?= htmlspecialchars($def['name']) ?> - RESERVA</title>
                <style>
                    body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; color: #1B1E3A; margin: 0; padding: 32px; background: #FFF; }
                    .header { display: flex; justify-content: space-between; align-items: flex-start; border-bottom: 2px solid #1B1E3A; padding-bottom: 16px; margin-bottom: 24px; }
                    .hotel-name { font-size: 24px; font-weight: 800; letter-spacing: 1px; color: #1B1E3A; }
                    .report-title { font-size: 18px; font-weight: 600; color: #4B5563; margin-top: 4px; }
                    .meta-block { font-size: 12px; color: #6B7280; text-align: right; line-height: 1.5; }
                    .summary-strip { background: #F8FAFC; border: 1px solid #E2E8F0; border-radius: 8px; padding: 12px 16px; margin-bottom: 24px; display: flex; gap: 24px; font-size: 13px; }
                    .summary-item { display: flex; flex-direction: column; }
                    .summary-item span:first-child { color: #6B7280; font-size: 11px; text-transform: uppercase; letter-spacing: 0.5px; }
                    .summary-item span:last-child { font-weight: 700; color: #1B1E3A; }
                    table { width: 100%; border-collapse: collapse; font-size: 12px; }
                    th { background: #1B1E3A; color: #FFF; text-align: left; padding: 10px 12px; font-weight: 600; text-transform: uppercase; font-size: 11px; letter-spacing: 0.5px; }
                    td { padding: 8px 12px; border-bottom: 1px solid #E5E7EB; color: #374151; }
                    tr:nth-child(even) td { background: #F9FAFB; }
                    .footer { margin-top: 32px; padding-top: 16px; border-top: 1px solid #E5E7EB; display: flex; justify-content: space-between; font-size: 11px; color: #9CA3AF; }
                    @media print {
                        body { padding: 0; }
                        .no-print { display: none !important; }
                    }
                </style>
            </head>
            <body>
                <div class="no-print" style="margin-bottom: 16px; display: flex; gap: 12px; justify-content: flex-end;">
                    <button onclick="window.print()" style="padding: 8px 16px; background: #1B1E3A; color: #FFF; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Print / Save as PDF</button>
                    <button onclick="window.close()" style="padding: 8px 16px; background: #E5E7EB; color: #374151; border: none; border-radius: 6px; font-weight: 600; cursor: pointer;">Close</button>
                </div>
                <div class="header">
                    <div>
                        <div class="hotel-name">RESERVA HOTEL & RESORT</div>
                        <div class="report-title"><?= htmlspecialchars($def['name']) ?></div>
                    </div>
                    <div class="meta-block">
                        <div><strong>Period:</strong> <?= htmlspecialchars($reportData['date_label']) ?></div>
                        <div><strong>Generated At:</strong> <?= date('M d, Y h:i A') ?></div>
                        <div><strong>Generated By:</strong> <?= htmlspecialchars($adminUser) ?></div>
                    </div>
                </div>

                <div class="summary-strip">
                    <div class="summary-item">
                        <span>Total Records</span>
                        <span><?= number_format($reportData['count']) ?> records</span>
                    </div>
                    <?php if (!empty($reportData['summary_metric'])): ?>
                    <div class="summary-item">
                        <span>Summary Metric</span>
                        <span><?= htmlspecialchars($reportData['summary_metric']) ?></span>
                    </div>
                    <?php endif; ?>
                    <div class="summary-item">
                        <span>Applied Filters</span>
                        <span><?= htmlspecialchars($reportData['filter_summary']) ?></span>
                    </div>
                </div>

                <table>
                    <thead>
                        <tr>
                            <?php foreach ($selectedCols as $colKey): ?>
                                <th><?= htmlspecialchars($def['all_cols'][$colKey] ?? $colKey) ?></th>
                            <?php endforeach; ?>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($reportData['rows'])): ?>
                            <tr><td colspan="<?= count($selectedCols) ?>" style="text-align: center; padding: 24px; color: #9CA3AF;">No records found matching criteria.</td></tr>
                        <?php else: ?>
                            <?php foreach ($reportData['rows'] as $r): ?>
                                <tr>
                                    <?php foreach ($selectedCols as $colKey): ?>
                                        <?php 
                                            $val = $r[$colKey] ?? '';
                                            if (in_array($colKey, ['total_amount', 'amount', 'price_per_night', 'refund_amount', 'price', 'total_revenue', 'total_discount_given', 'booking_revenue']) && is_numeric($val)) {
                                                $val = '₱' . number_format((float)$val, 2);
                                            }
                                        ?>
                                        <td><?= htmlspecialchars($val) ?></td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>

                <div class="footer">
                    <div>Confidential Operational Hotel Report &bull; RESERVA Admin</div>
                    <div>Page 1 of 1</div>
                </div>
                <script>
                    window.onload = function() {
                        setTimeout(function() { window.print(); }, 500);
                    };
                </script>
            </body>
            </html>
            <?php
            exit;
        }

        // CSV OUTPUT
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Pragma: no-cache');
        header('Expires: 0');

        $out = fopen('php://output', 'w');
        // UTF-8 BOM for Excel
        fprintf($out, chr(0xEF).chr(0xBB).chr(0xBF));

        // Header row
        $headers = [];
        foreach ($selectedCols as $colKey) {
            $headers[] = $def['all_cols'][$colKey] ?? ucfirst(str_replace('_', ' ', $colKey));
        }
        fputcsv($out, $headers);

        // Data rows
        foreach ($reportData['rows'] as $row) {
            $line = [];
            foreach ($selectedCols as $colKey) {
                $val = $row[$colKey] ?? '';
                if (in_array($colKey, ['total_amount', 'amount', 'price_per_night', 'refund_amount', 'price', 'total_revenue', 'total_discount_given', 'booking_revenue']) && is_numeric($val)) {
                    $val = number_format((float)$val, 2, '.', '');
                }
                $line[] = $val;
            }
            fputcsv($out, $line);
        }

        fclose($out);
        exit;
    } catch (Exception $e) {
        die("Export failed: " . htmlspecialchars($e->getMessage()));
    }
}

// ---------------------------------------------------------
// PRE-FETCH DATA FOR UI RENDERING
// ---------------------------------------------------------
$reportDefs = getReportDefinitions();

// Dynamic Filter Lists
$roomTypes = $pdo->query("SELECT DISTINCT room_type FROM reserva_rooms ORDER BY room_type")->fetchAll(PDO::FETCH_COLUMN);
$paymentMethods = $pdo->query("SELECT DISTINCT payment_method FROM reserva_payments WHERE payment_method IS NOT NULL AND payment_method != '' ORDER BY payment_method")->fetchAll(PDO::FETCH_COLUMN);
$staffMembers = $pdo->query("SELECT id, name FROM reserva_users WHERE role='admin' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
$requestDepts = $pdo->query("SELECT DISTINCT department FROM reserva_guest_requests WHERE department IS NOT NULL ORDER BY department")->fetchAll(PDO::FETCH_COLUMN);
$addonCategories = $pdo->query("SELECT DISTINCT category FROM reserva_addons WHERE category IS NOT NULL ORDER BY category")->fetchAll(PDO::FETCH_COLUMN);

// Approximate record counts for each report type
$recordCounts = [
    'reservations' => $pdo->query("SELECT COUNT(*) FROM reserva_reservations")->fetchColumn(),
    'payments' => $pdo->query("SELECT COUNT(*) FROM reserva_payments")->fetchColumn(),
    'inventory' => $pdo->query("SELECT COUNT(*) FROM reserva_rooms")->fetchColumn(),
    'refunds' => $pdo->query("SELECT COUNT(*) FROM reserva_refunds")->fetchColumn(),
    'housekeeping' => $pdo->query("SELECT COUNT(*) FROM reserva_rooms")->fetchColumn(),
    'guest_requests' => $pdo->query("SELECT COUNT(*) FROM reserva_guest_requests")->fetchColumn(),
    'addons' => $pdo->query("SELECT COUNT(*) FROM reserva_addons")->fetchColumn(),
    'promotions' => $pdo->query("SELECT COUNT(*) FROM reserva_promotions")->fetchColumn(),
];

// Fetch recent exports
$recentExports = $pdo->query("
    SELECT * FROM reserva_report_exports 
    ORDER BY created_at DESC 
    LIMIT 8
")->fetchAll(PDO::FETCH_ASSOC);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <?php require_once __DIR__ . '/../includes/favicon.php'; echo reservaFaviconLinks('../'); ?>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports - RESERVA Admin</title>
    <link rel="stylesheet" href="../assets/css/style.css?v=<?= time() ?>">
    <style>
        /* ---------------------------------------------------------
           RESERVA OPERATIONAL REPORT CENTER STYLING
           --------------------------------------------------------- */
        :root {
            --report-border: #E2E8F0;
            --report-bg-subtle: #F8FAFC;
            --report-navy: #1B1E3A;
            --report-gold: #D4AF37;
            --report-text-muted: #64748B;
        }
        body.dark, [data-theme="dark"] {
            --report-border: #2D3748;
            --report-bg-subtle: #1A202C;
            --report-navy: #F8FAFC;
            --report-text-muted: #A0AEC0;
        }

        .reports-workspace {
            display: flex;
            flex-direction: column;
            gap: 28px;
            margin-bottom: 48px;
        }

        /* Top Header Area */
        .reports-header-row {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            flex-wrap: wrap;
        }
        .reports-header-actions {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        /* Preset Shortcuts Strip */
        .presets-bar {
            display: flex;
            align-items: center;
            gap: 8px;
            background: var(--admin-surface, #FFFFFF);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: var(--admin-toolbar-radius, 16px);
            padding: 12px 18px;
            flex-wrap: wrap;
            box-shadow: var(--admin-shadow-sm);
        }
        .preset-title {
            font-size: 12px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.6px;
            color: var(--report-text-muted);
            margin-right: 4px;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .preset-pill {
            padding: 6px 12px;
            border-radius: var(--admin-btn-radius, 10px);
            font-size: 12px;
            font-weight: 600;
            background: var(--report-bg-subtle);
            border: 1px solid var(--admin-border, #E2E8F0);
            color: var(--text-main, #1B1E3A);
            cursor: pointer;
            transition: all 0.2s ease;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .preset-pill:hover {
            background: var(--primary, #1B1E3A);
            color: #FFFFFF;
            border-color: var(--primary, #1B1E3A);
            transform: translateY(-1px);
        }

        /* Catalog Grid of Cards */
        .catalog-section-title {
            font-size: 15px;
            font-weight: 700;
            color: var(--text-main, #1B1E3A);
            margin: 0 0 14px 0;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .catalog-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
        }
        @media (max-width: 1280px) {
            .catalog-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 680px) {
            .catalog-grid { grid-template-columns: 1fr; }
        }

        .report-card {
            background: var(--admin-surface, #FFFFFF);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: var(--admin-card-radius, 20px);
            padding: 20px 22px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            transition: transform 0.2s ease, box-shadow 0.2s ease, border-color 0.2s ease;
            box-shadow: var(--admin-shadow);
            cursor: pointer;
            position: relative;
        }
        .report-card:hover {
            transform: translateY(-2px);
            border-color: var(--primary, #1B1E3A);
            box-shadow: var(--admin-shadow-hover);
        }
        .report-card.active-card {
            border-color: var(--primary, #1B1E3A);
            background: rgba(27,30,58,0.02);
            box-shadow: 0 0 0 2px var(--primary, #1B1E3A);
        }
        .card-top {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            margin-bottom: 12px;
        }
        .card-icon {
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: rgba(27,30,58,0.06);
            color: var(--text-main, #1B1E3A);
            display: flex;
            align-items: center;
            justify-content: center;
        }
        .card-formats {
            display: flex;
            gap: 4px;
        }
        .format-badge {
            font-size: 12px;
            font-weight: 700;
            padding: 2px 6px;
            border-radius: 4px;
            background: var(--report-bg-subtle);
            border: 1px solid var(--border-color, #E2E8F0);
            color: var(--report-text-muted);
            letter-spacing: 0.5px;
        }
        .card-title {
            font-size: 15px;
            font-weight: 600;
            color: var(--text-main, #1B1E3A);
            margin: 0 0 6px 0;
        }
        .card-desc {
            font-size: 12px;
            color: var(--report-text-muted);
            line-height: 1.4;
            margin: 0 0 14px 0;
            min-height: 34px;
        }
        .card-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 12px;
            color: var(--report-text-muted);
            border-top: 1px solid var(--border-color, #E2E8F0);
            padding-top: 10px;
            margin-bottom: 12px;
        }
        .card-btn {
            width: 100%;
            padding: 8px 12px;
            background: var(--report-bg-subtle);
            border: 1px solid var(--border-color, #E2E8F0);
            border-radius: 8px;
            color: var(--text-main, #1B1E3A);
            font-size: 12px;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .report-card:hover .card-btn {
            background: var(--primary, #1B1E3A);
            color: #FFFFFF;
            border-color: var(--primary, #1B1E3A);
        }

        /* Report Builder Container */
        .builder-card {
            background: var(--admin-surface, #FFFFFF);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: var(--admin-card-radius, 20px);
            padding: 24px;
            box-shadow: var(--admin-shadow);
        }
        .builder-header {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 20px;
            padding-bottom: 16px;
            border-bottom: 1px solid var(--border-color, #E2E8F0);
            flex-wrap: wrap;
            gap: 12px;
        }
        .builder-title {
            font-size: 17px;
            font-weight: 700;
            color: var(--text-main, #1B1E3A);
            margin: 0;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .builder-subtitle {
            font-size: 13px;
            color: var(--report-text-muted);
            margin-top: 2px;
        }

        /* Form Controls Grid */
        .builder-grid {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 16px;
            margin-bottom: 20px;
        }
        @media (max-width: 1024px) {
            .builder-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 600px) {
            .builder-grid { grid-template-columns: 1fr; }
        }

        .builder-col-span2 {
            grid-column: span 2;
        }
        @media (max-width: 1024px) {
            .builder-col-span2 { grid-column: span 2; }
        }
        @media (max-width: 600px) {
            .builder-col-span2 { grid-column: span 1; }
        }

        .form-group {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .form-label {
            font-size: 12px;
            font-weight: 600;
            color: var(--text-main, #1B1E3A);
            display: flex;
            align-items: center;
            gap: 4px;
        }
        .form-control {
            height: 38px;
            padding: 0 12px;
            border: 1px solid var(--border-color, #E2E8F0);
            border-radius: 8px;
            font-family: inherit;
            font-size: 13px;
            color: var(--text-main, #1B1E3A);
            background: var(--bg-card, #FFFFFF);
            outline: none;
            transition: border-color 0.2s, box-shadow 0.2s;
        }
        .form-control:focus {
            border-color: var(--primary, #1B1E3A);
            box-shadow: 0 0 0 3px rgba(27,30,58,0.08);
        }

        /* Date Presets Row */
        .date-presets-row {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
            margin-top: 6px;
        }
        .date-btn {
            background: var(--report-bg-subtle);
            border: 1px solid var(--border-color, #E2E8F0);
            border-radius: 6px;
            padding: 4px 8px;
            font-size: 12px;
            font-weight: 600;
            color: var(--report-text-muted);
            cursor: pointer;
            transition: all 0.15s;
        }
        .date-btn:hover, .date-btn.active {
            background: var(--primary, #1B1E3A);
            color: #FFFFFF;
            border-color: var(--primary, #1B1E3A);
        }

        /* Column Selection Accordion */
        .columns-container {
            border: 1px solid var(--border-color, #E2E8F0);
            border-radius: 10px;
            margin-bottom: 20px;
            overflow: hidden;
            background: var(--report-bg-subtle);
        }
        .columns-header {
            padding: 12px 16px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            cursor: pointer;
            user-select: none;
        }
        .columns-title {
            font-size: 13px;
            font-weight: 600;
            color: var(--text-main, #1B1E3A);
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .columns-actions {
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .columns-btn {
            font-size: 12px;
            font-weight: 600;
            background: transparent;
            border: none;
            color: var(--primary, #1B1E3A);
            cursor: pointer;
            text-decoration: underline;
        }
        .columns-grid {
            padding: 16px;
            background: var(--bg-card, #FFFFFF);
            border-top: 1px solid var(--border-color, #E2E8F0);
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 12px;
        }
        @media (max-width: 1024px) {
            .columns-grid { grid-template-columns: repeat(2, 1fr); }
        }
        @media (max-width: 500px) {
            .columns-grid { grid-template-columns: 1fr; }
        }
        .col-checkbox-label {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 12px;
            color: var(--text-main, #1B1E3A);
            cursor: pointer;
        }
        .col-checkbox-label input {
            cursor: pointer;
            accent-color: var(--primary, #1B1E3A);
        }

        /* Action Toolbar */
        .builder-actions-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 14px;
            padding-top: 16px;
            border-top: 1px solid var(--border-color, #E2E8F0);
        }
        .format-selection {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .btn-group {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .btn-preview {
            height: 40px;
            padding: 0 18px;
            background: var(--report-bg-subtle);
            border: 1px solid var(--border-color, #E2E8F0);
            border-radius: 8px;
            color: var(--text-main, #1B1E3A);
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s;
        }
        .btn-preview:hover {
            background: var(--border-color, #E2E8F0);
            color: var(--text-main, #1B1E3A);
        }
        .btn-generate {
            height: 40px;
            padding: 0 20px;
            background: var(--primary, #1B1E3A);
            border: none;
            border-radius: 8px;
            color: #FFFFFF;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 8px;
            transition: all 0.2s;
            box-shadow: 0 2px 6px rgba(27,30,58,0.15);
        }
        .btn-generate:hover {
            background: #282C52;
            box-shadow: 0 4px 12px rgba(27,30,58,0.25);
            transform: translateY(-1px);
        }

        /* Live Preview Card */
        .preview-card {
            background: var(--admin-surface, #FFFFFF);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: var(--admin-card-radius, 20px);
            box-shadow: var(--admin-shadow);
            overflow: hidden;
        }
        .preview-header {
            padding: 18px 24px;
            border-bottom: 1px solid var(--admin-border, #E2E8F0);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px;
            background: var(--report-bg-subtle);
        }
        .preview-meta-row {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .preview-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12px;
            font-weight: 600;
            padding: 4px 10px;
            border-radius: var(--admin-input-radius, 10px);
            background: var(--admin-surface, #FFFFFF);
            border: 1px solid var(--admin-border, #E2E8F0);
            color: var(--text-main, #1B1E3A);
        }
        .preview-table-wrap {
            overflow-x: auto;
            max-height: 480px;
        }
        .preview-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 13px;
        }
        .preview-table th {
            position: sticky;
            top: 0;
            background: var(--report-bg-subtle);
            color: var(--report-text-muted);
            font-weight: 600;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 12px 18px;
            border-bottom: 1px solid var(--admin-border, #E2E8F0);
            text-align: left;
            white-space: nowrap;
            z-index: 2;
        }
        .preview-table td {
            padding: 12px 18px;
            border-bottom: 1px solid var(--admin-border, #E2E8F0);
            color: var(--text-main, #1B1E3A);
            white-space: nowrap;
        }
        .preview-table tr:hover td {
            background: rgba(27,30,58,0.02);
        }

        /* Recent Exports Table */
        .recent-card {
            background: var(--admin-surface, #FFFFFF);
            border: 1px solid var(--admin-border, #E2E8F0);
            border-radius: var(--admin-card-radius, 20px);
            box-shadow: var(--admin-shadow);
            overflow: hidden;
        }
        .recent-header {
            padding: 18px 24px;
            border-bottom: 1px solid var(--border-color, #E2E8F0);
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .recent-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            font-size: 13px;
        }
        .recent-table th {
            background: var(--report-bg-subtle);
            color: var(--report-text-muted);
            font-weight: 600;
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 12px 20px;
            border-bottom: 1px solid var(--border-color, #E2E8F0);
            text-align: left;
        }
        .recent-table td {
            padding: 14px 20px;
            border-bottom: 1px solid var(--border-color, #E2E8F0);
            color: var(--text-main, #1B1E3A);
        }
        .btn-download-sm {
            padding: 6px 12px;
            background: var(--report-bg-subtle);
            border: 1px solid var(--border-color, #E2E8F0);
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            color: var(--text-main, #1B1E3A);
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: all 0.2s;
        }
        .btn-download-sm:hover {
            background: var(--primary, #1B1E3A);
            color: #FFFFFF;
            border-color: var(--primary, #1B1E3A);
        }

        /* Empty state */
        .empty-state-box {
            padding: 48px 24px;
            text-align: center;
            color: var(--report-text-muted);
        }
        .empty-state-box svg {
            color: #CBD5E1;
            margin-bottom: 12px;
        }
        .empty-state-title {
            font-size: 15px;
            font-weight: 600;
            color: var(--text-main, #1B1E3A);
            margin-bottom: 4px;
        }

        /* Dynamic filter containers */
        .dynamic-filter-group {
            display: contents;
        }
        .filter-hidden {
            display: none !important;
        }
    </style>
</head>
<body class="insights-page">
<div class="admin-layout">
    <?php include 'sidebar.php'; ?>
    <link rel="stylesheet" href="../assets/css/insights.css?v=1">
    <main class="admin-content insights-content" id="admin-main" tabindex="-1">
        
        <!-- Floating Greeting Header -->
        <div class="admin-topbar-floating">
            <div class="greeting-box">
                <div class="text-muted">Welcome back,</div>
                <div class="admin-name"><?= htmlspecialchars($_SESSION['name'] ?? 'Administrator') ?>!</div>
            </div>
            <?php include '../includes/notifications_dropdown.php'; ?>
        </div>

        <div class="reports-workspace">
            
            <!-- Page Header -->
            <div class="reports-header-row">
                <div class="page-header" style="margin: 0;">
                    <div>
                        <div class="admin-eyebrow">INSIGHTS & REPORTS</div>
                        <h1 class="icon-heading" style="margin: 0 0 4px 0;">
                            <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/>
                                <polyline points="14 2 14 8 20 8"/>
                                <line x1="16" y1="13" x2="8" y2="13"/>
                                <line x1="16" y1="17" x2="8" y2="17"/>
                                <polyline points="10 9 9 9 8 9"/>
                            </svg>
                            Reports
                        </h1>
                        <p style="margin: 0; color: var(--report-text-muted); font-size: 14px;">Generate and download hotel operational reports.</p>
                    </div>
                </div>
                <div class="reports-header-actions">
                    <a href="#recentExports" id="openRecentExports" class="btn-preview" style="text-decoration: none;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>
                        Recent Exports
                    </a>
                    <a href="#reportBuilder" id="openReportBuilder" class="btn-generate" style="text-decoration: none;">
                        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>
                        Generate Report
                    </a>
                </div>
            </div>

            <!-- Saved Preset Configurations -->
            <div class="presets-bar" data-report-catalog>
                <span class="preset-title">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"/></svg>
                    Saved Configurations:
                </span>
                <button type="button" class="preset-pill" onclick="applyPreset('monthly_res')">Monthly Reservations</button>
                <button type="button" class="preset-pill" onclick="applyPreset('pending_payments')">Pending Payments</button>
                <button type="button" class="preset-pill" onclick="applyPreset('room_inventory')">Room Inventory &amp; HK</button>
                <button type="button" class="preset-pill" onclick="applyPreset('guest_requests')">Daily Guest Requests</button>
                <button type="button" class="preset-pill" onclick="applyPreset('active_promos')">Active Promotions</button>
            </div>

            <!-- Available Report Catalog Cards -->
            <section data-report-catalog id="reportCatalog" aria-labelledby="reportCatalogTitle">
                <div class="catalog-section-title">
                    <h2 id="reportCatalogTitle">Available Operational Reports</h2>
                    <span style="font-size: 12px; font-weight: 500; color: var(--report-text-muted);">8 active operational datasets</span>
                </div>
                <div class="catalog-grid">
                    <?php 
                    $cardIcons = [
                        'reservations' => '<path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/>',
                        'payments' => '<rect x="1" y="4" width="22" height="16" rx="2" ry="2"/><line x1="1" y1="10" x2="23" y2="10"/>',
                        'inventory' => '<path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/>',
                        'refunds' => '<polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/>',
                        'housekeeping' => '<path d="M12 3l1.91 5.81a2 2 0 0 0 1.28 1.28L21 12l-5.81 1.91a2 2 0 0 0-1.28 1.28L12 21l-1.91-5.81a2 2 0 0 0-1.28-1.28L3 12l5.81-1.91a2 2 0 0 0 1.28-1.28L12 3z"/>',
                        'guest_requests' => '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.73 21a2 2 0 0 1-3.46 0"/>',
                        'addons' => '<circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="16"/><line x1="8" y1="12" x2="16" y2="12"/>',
                        'promotions' => '<path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/>'
                    ];
                    foreach ($reportDefs as $key => $def): 
                    ?>
                    <article data-admin-enter class="report-card" id="card_<?= $key ?>" data-report-type="<?= $key ?>">
                        <div>
                            <div class="card-top">
                                <div class="card-icon">
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                        <?= $cardIcons[$key] ?? '' ?>
                                    </svg>
                                </div>
                                <div class="card-formats">
                                    <?php foreach ($def['formats'] as $fmt): ?>
                                        <span class="format-badge"><?= $fmt ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </div>
                            <h3 class="card-title"><?= htmlspecialchars($def['name']) ?></h3>
                            <p class="card-desc"><?= htmlspecialchars($def['desc']) ?></p>
                        </div>
                        <div>
                            <div class="card-meta">
                                <span><span data-admin-count="<?= (int) ($recordCounts[$key] ?? 0) ?>" data-admin-format="number" data-admin-decimals="0" data-admin-grouping="true"><?= number_format($recordCounts[$key] ?? 0) ?></span> <?= ($recordCounts[$key]??0)==1?'record':'records' ?></span>
                                <span>Snapshot: <?= date('M d, g:i A') ?></span>
                            </div>
                            <button type="button" class="card-btn" aria-label="Configure <?= htmlspecialchars($def['name']) ?>">
                                <span>Configure &amp; Generate</span>
                                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="9 18 15 12 9 6"/></svg>
                            </button>
                        </div>
                    </article>
                    <?php endforeach; ?>
                </div>
            </section>

            <section id="reportWorkspace" hidden aria-labelledby="builderReportTitle">
                <div class="report-workspace-nav"><button type="button" class="btn-preview" id="backToReports">← Back to reports</button><span>Configure · Preview · Download</span></div>
                <div class="report-editor-layout">
            <!-- Report Builder -->
            <div data-admin-enter class="builder-card" id="reportBuilder">
                <div class="builder-header">
                    <div>
                        <h2 class="builder-title" id="builderReportTitle" tabindex="-1">
                            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20h9"/><path d="M16.5 3.5a2.121 2.121 0 0 1 3 3L7 19l-4 1 1-4L16.5 3.5z"/></svg>
                            Report Builder: <span id="builderReportName" style="color: var(--report-gold);">Reservations Report</span>
                        </h2>
                        <div class="builder-subtitle">Define scope, filters, and target columns before generating export.</div>
                    </div>
                    <div>
                        <select aria-label="Report type" id="reportTypeSelect" class="form-control" style="font-weight: 600;" onchange="openReport(this.value)">
                            <?php foreach ($reportDefs as $k => $d): ?>
                                <option value="<?= $k ?>"><?= htmlspecialchars($d['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <form id="reportForm" onsubmit="event.preventDefault(); triggerPreview();">
                    <input type="hidden" name="report_type" id="hiddenReportType" value="reservations">
                    <input type="hidden" name="date_preset" id="hiddenDatePreset" value="this_month">

                    <div class="builder-grid">
                        
                        <!-- Date Range Selector -->
                        <div class="form-group builder-col-span2" id="dateFilterSection">
                            <label class="form-label">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                Date Range
                            </label>
                            <div style="display: flex; gap: 8px;">
                                <input type="date" name="start_date" id="inputStartDate" class="form-control" style="flex: 1;" onchange="setCustomDate()">
                                <input type="date" name="end_date" id="inputEndDate" class="form-control" style="flex: 1;" onchange="setCustomDate()">
                            </div>
                            <div class="date-presets-row">
                                <button type="button" class="date-btn" data-preset="today" onclick="setDatePreset('today')">Today</button>
                                <button type="button" class="date-btn" data-preset="last_7_days" onclick="setDatePreset('last_7_days')">Last 7 Days</button>
                                <button type="button" class="date-btn active" data-preset="this_month" onclick="setDatePreset('this_month')">This Month</button>
                                <button type="button" class="date-btn" data-preset="last_month" onclick="setDatePreset('last_month')">Last Month</button>
                                <button type="button" class="date-btn" data-preset="this_year" onclick="setDatePreset('this_year')">This Year</button>
                                <button type="button" class="date-btn" data-preset="all_time" onclick="setDatePreset('all_time')">All Time</button>
                            </div>
                        </div>

                        <!-- ================= DYNAMIC CONTEXTUAL FILTERS ================= -->

                        <!-- 1. Reservations Filters -->
                        <div class="dynamic-filter-group" id="filters_reservations">
                            <div class="form-group">
                                <label class="form-label">Room Type</label>
                                <select name="room_type" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Room Types</option>
                                    <?php foreach ($roomTypes as $rt): ?>
                                        <option value="<?= htmlspecialchars($rt) ?>"><?= htmlspecialchars($rt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Reservation Status</label>
                                <select name="res_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Statuses</option>
                                    <option value="confirmed">Confirmed</option>
                                    <option value="checked_in">Checked In</option>
                                    <option value="completed">Completed</option>
                                    <option value="pending">Pending</option>
                                    <option value="cancelled">Cancelled</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Payment Status</label>
                                <select name="payment_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Payment Statuses</option>
                                    <option value="paid">Paid</option>
                                    <option value="pending">Pending</option>
                                    <option value="partial">Partial</option>
                                    <option value="refunded">Refunded</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Booking Source</label>
                                <select name="booking_source" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Sources</option>
                                    <option value="online">Online Booking</option>
                                    <option value="walkin">Walk-in Desk</option>
                                    <option value="admin">Admin Portal</option>
                                </select>
                            </div>
                        </div>

                        <!-- 2. Payments Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_payments">
                            <div class="form-group">
                                <label class="form-label">Payment Method</label>
                                <select name="payment_method" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Payment Methods</option>
                                    <?php foreach ($paymentMethods as $pm): ?>
                                        <option value="<?= htmlspecialchars($pm) ?>"><?= htmlspecialchars($pm) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Payment Status</label>
                                <select name="pay_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Statuses</option>
                                    <option value="paid">Paid</option>
                                    <option value="pending">Pending</option>
                                    <option value="failed">Failed</option>
                                </select>
                            </div>
                        </div>

                        <!-- 3. Room Availability (Inventory) Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_inventory">
                            <div class="form-group">
                                <label class="form-label">Room Type</label>
                                <select name="room_type" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Room Types</option>
                                    <?php foreach ($roomTypes as $rt): ?>
                                        <option value="<?= htmlspecialchars($rt) ?>"><?= htmlspecialchars($rt) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Room Status</label>
                                <select name="room_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Room Statuses</option>
                                    <option value="available">Available</option>
                                    <option value="occupied">Occupied</option><option value="reserved">Reserved now</option><option value="used">Turnover needed</option><option value="cleaning">Cleaning</option>
                                    <option value="maintenance">Maintenance</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Housekeeping Status</label>
                                <select name="hk_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Housekeeping</option>
                                    <option value="clean">Clean</option>
                                    <option value="used">Used</option>
                                    <option value="in_progress">In Progress</option>
                                </select>
                            </div>
                        </div>

                        <!-- 4. Refunds Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_refunds">
                            <div class="form-group">
                                <label class="form-label">Refund Status</label>
                                <select name="refund_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Statuses</option>
                                    <option value="pending">Pending Review</option>
                                    <option value="approved">Approved</option>
                                    <option value="processed">Processed</option>
                                    <option value="rejected">Rejected</option>
                                </select>
                            </div>
                        </div>

                        <!-- 5. Housekeeping Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_housekeeping">
                            <div class="form-group">
                                <label class="form-label">Housekeeping Status</label>
                                <select name="hk_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Cleanliness States</option>
                                    <option value="used">Used (Turnover)</option>
                                    <option value="in_progress">Cleaning in Progress</option>
                                    <option value="clean">Ready &amp; Clean</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Room Status</label>
                                <select name="room_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Room Statuses</option>
                                    <option value="available">Available</option>
                                    <option value="occupied">Occupied</option><option value="reserved">Reserved now</option><option value="used">Turnover needed</option><option value="cleaning">Cleaning</option>
                                    <option value="maintenance">Under Maintenance</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Assigned Staff</label>
                                <select name="staff_id" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Staff</option>
                                    <?php foreach ($staffMembers as $sm): ?>
                                        <option value="<?= $sm['id'] ?>"><?= htmlspecialchars($sm['name']) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                        </div>

                        <!-- 6. Guest Requests Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_guest_requests">
                            <div class="form-group">
                                <label class="form-label">Department</label>
                                <select name="department" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Departments</option>
                                    <?php foreach ($requestDepts as $dept): ?>
                                        <option value="<?= htmlspecialchars($dept) ?>"><?= ucfirst(htmlspecialchars($dept)) ?></option>
                                    <?php endforeach; ?>
                                    <option value="front_desk">Front Desk</option>
                                    <option value="housekeeping">Housekeeping</option>
                                    <option value="maintenance">Maintenance</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Priority</label>
                                <select name="priority" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Priorities</option>
                                    <option value="urgent">Urgent</option>
                                    <option value="high">High</option>
                                    <option value="normal">Normal</option>
                                    <option value="low">Low</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Status</label>
                                <select name="req_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Statuses</option>
                                    <option value="pending">Pending</option>
                                    <option value="in_progress">In Progress</option>
                                    <option value="completed">Completed</option>
                                    <option value="dismissed">Dismissed</option>
                                </select>
                            </div>
                        </div>

                        <!-- 7. Add-ons Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_addons">
                            <div class="form-group">
                                <label class="form-label">Category</label>
                                <select name="category" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Categories</option>
                                    <?php foreach ($addonCategories as $cat): ?>
                                        <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Availability</label>
                                <select name="is_available" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Availability</option>
                                    <option value="1">Available</option>
                                    <option value="0">Unavailable</option>
                                </select>
                            </div>
                        </div>

                        <!-- 8. Promotions Filters -->
                        <div class="dynamic-filter-group filter-hidden" id="filters_promotions">
                            <div class="form-group">
                                <label class="form-label">Status</label>
                                <select name="promo_status" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Statuses</option>
                                    <option value="active">Active</option>
                                    <option value="inactive">Disabled</option>
                                </select>
                            </div>
                            <div class="form-group">
                                <label class="form-label">Discount Type</label>
                                <select name="discount_type" class="form-control" onchange="triggerPreview()">
                                    <option value="all">All Types</option>
                                    <option value="percentage">Percentage (%)</option>
                                    <option value="fixed">Fixed Amount (₱)</option>
                                </select>
                            </div>
                        </div>

                    </div>

                    <?php stayInsightsMarkup(['bookings'=>0,'hours'=>0.0,'revenue'=>0.0], '', true); ?>

                    <!-- Column Customizer (Accordion) -->
                    <div class="columns-container">
                        <div class="columns-header">
                            <div class="columns-title">
                                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"/><line x1="8" y1="12" x2="21" y2="12"/><line x1="8" y1="18" x2="21" y2="18"/><line x1="3" y1="6" x2="3.01" y2="6"/><line x1="3" y1="12" x2="3.01" y2="12"/><line x1="3" y1="18" x2="3.01" y2="18"/></svg>
                                <button type="button" class="columns-toggle" aria-expanded="false" aria-controls="columnCheckboxes" onclick="toggleColumnBox()">Report columns <span aria-hidden="true">⌄</span></button>
                                <span id="colCountBadge" style="font-size: 12px; padding: 2px 8px; border-radius: 12px; background: rgba(27,30,58,0.08); color: var(--text-main, #1B1E3A);">10 columns</span>
                            </div>
                            <div class="columns-actions">
                                <button type="button" class="columns-btn" onclick="selectAllColumns(true)">Select All</button>
                                <span style="color: var(--report-border);">&bull;</span>
                                <button type="button" class="columns-btn" onclick="resetDefaultColumns()">Reset to Default</button>
                            </div>
                        </div>
                        <div class="columns-grid" id="columnCheckboxes" hidden>
                            <!-- Populated dynamically via JS based on selected report -->
                        </div>
                    </div>

                    <!-- Action Bar -->
                    <div class="builder-actions-bar">
                        <div class="format-selection">
                            <label class="form-label" style="margin: 0;">Export Format:</label>
                            <select id="exportFormat" class="form-control" style="width: 140px; height: 38px;">
                                <option value="csv">CSV (.csv)</option>
                                <option value="print">Print / Save PDF</option>
                            </select>
                        </div>
                        <div class="btn-group">
                            <button type="button" class="btn-preview" id="btnPreview" onclick="triggerPreview()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/></svg>
                                Preview Report
                            </button>
                            <button type="button" data-admin-export class="btn-generate" id="btnDownload" disabled onclick="executeExport()">
                                <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                Generate &amp; Download
                            </button>
                        </div>
                    </div>

                </form>
            </div>

            <!-- Live Report Preview Section -->
            <div data-admin-enter class="preview-card" id="reportPreview" aria-labelledby="reportPreviewTitle">
                <div class="preview-header">
                    <div>
                        <h2 id="reportPreviewTitle">Live Report Scope &amp; Preview</h2>
                        <div style="font-size: 12px; color: var(--report-text-muted);">
                            Showing sample preview rows. All matching records will be included in the exported file.
                        </div>
                    </div>
                    <div class="preview-meta-row">
                        <span class="preview-pill" id="previewPillCount">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="20" x2="18" y2="10"/><line x1="12" y1="20" x2="12" y2="4"/><line x1="6" y1="20" x2="6" y2="14"/></svg>
                            <span id="previewCountText">0 records</span>
                        </span>
                        <span class="preview-pill" id="previewPillPeriod">
                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2" ry="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                            <span id="previewPeriodText">This Month</span>
                        </span>
                        <span class="preview-pill" id="previewPillMetric" style="background: rgba(212, 175, 55, 0.1); border-color: rgba(212, 175, 55, 0.3); color: #B45309;">
                            <span id="previewMetricText">-</span>
                        </span>
                    </div>
                </div>
                
                <div id="reportPreviewStatus" class="report-preview-status" role="status" aria-live="polite"></div>
                <button type="button" class="btn-preview report-retry" id="retryPreview" hidden>Retry preview</button>
                <div class="preview-table-wrap" tabindex="0" role="region" aria-label="Report preview table">
                    <table class="preview-table" id="previewTable">
                        <thead id="previewThead">
                            <tr><th>Loading preview...</th></tr>
                        </thead>
                        <tbody id="previewTbody">
                            <tr><td style="padding: 24px; text-align: center; color: var(--report-text-muted);">Configuring report parameters...</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>

            </div>
            </section>

            <!-- Recent Exports Section -->
            <section data-admin-enter class="recent-card" id="recentExports" data-report-catalog aria-labelledby="recentExportsTitle">
                <div class="recent-header">
                    <div>
                        <h2 id="recentExportsTitle">Recent Generated Exports</h2>
                        <p style="margin: 0; font-size: 13px; color: var(--report-text-muted);">Audit log of operational reports generated by administrators.</p>
                    </div>
                    <span style="font-size: 12px; font-weight: 600; color: var(--report-text-muted);">
                        <?= count($recentExports) ?> logged exports
                    </span>
                </div>
                <div style="overflow-x: auto;">
                    <table class="recent-table">
                        <thead>
                            <tr>
                                <th>Report</th>
                                <th>Period</th>
                                <th>Format</th>
                                <th>Generated By</th>
                                <th>Generated At</th>
                                <th>Records</th>
                                <th style="text-align: right;">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if (empty($recentExports)): ?>
                                <tr><td colspan="7" style="text-align: center; padding: 24px; color: var(--report-text-muted);">No reports exported yet. Generate your first report above.</td></tr>
                            <?php else: ?>
                                <?php foreach ($recentExports as $exp): ?>
                                <tr>
                                    <td>
                                        <div style="font-weight: 600; color: var(--text-main, #1B1E3A);">
                                            <?= htmlspecialchars($exp['report_name']) ?>
                                        </div>
                                        <div style="font-size: 12px; color: var(--report-text-muted);">
                                            <?= htmlspecialchars($exp['filter_summary'] ?? 'Default') ?>
                                        </div>
                                    </td>
                                    <td>
                                        <span style="font-size: 12px;"><?= htmlspecialchars($exp['date_range_label']) ?></span>
                                    </td>
                                    <td>
                                        <span class="format-badge" style="text-transform: uppercase; font-weight: 700;">
                                            <?= htmlspecialchars($exp['format']) ?>
                                        </span>
                                    </td>
                                    <td>
                                        <span style="font-size: 13px;"><?= htmlspecialchars($exp['generated_by']) ?></span>
                                    </td>
                                    <td>
                                        <div style="font-size: 12px;"><?= date('M d, Y', strtotime($exp['created_at'])) ?></div>
                                        <div style="font-size: 12px; color: var(--report-text-muted);"><?= date('h:i A', strtotime($exp['created_at'])) ?></div>
                                    </td>
                                    <td>
                                        <span style="font-weight: 600;"><?= number_format($exp['record_count']) ?> records</span>
                                    </td>
                                    <td style="text-align: right;">
                                        <a data-admin-export href="?action=redownload&export_id=<?= $exp['id'] ?>" class="btn-download-sm">
                                            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                                            Download
                                        </a>
                                    </td>
                                </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </section>

        </div>
    </main>
</div>

<!-- ================= REPORT CENTER CLIENT LOGIC ================= -->
<script>
const reportDefinitions = <?= json_encode($reportDefs) ?>;

</script>
<script src="../assets/js/reports-export.js?v=1" defer></script>

<style>
@keyframes spin { 100% { transform: rotate(360deg); } }
.spin { animation: spin 1s linear infinite; }
</style>

</body>
</html>
