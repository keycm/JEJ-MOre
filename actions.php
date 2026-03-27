<?php
// actions.php
include 'config.php';

$action = $_POST['action'] ?? '';

if($action == 'reserve'){
    checkLogin();
    $user_id = $_SESSION['user_id'];
    $lot_id = $_POST['lot_id'];
    
    // Captured Fields
    $contact = $_POST['contact_number'];
    $birth = $_POST['birth_date'];
    $address = $_POST['address'];
    
    // Helper function for uploads
    function uploadFile($fileInputName){
        $target_dir = "uploads/";
        if(!is_dir($target_dir)) mkdir($target_dir);
        $filename = time() . "_" . basename($_FILES[$fileInputName]["name"]);
        move_uploaded_file($_FILES[$fileInputName]["tmp_name"], $target_dir . $filename);
        return $filename;
    }

    $valid_id_file = uploadFile('valid_id');
    $selfie_id_file = uploadFile('selfie_id');
    $proof_file = uploadFile('proof');

    $stmt = $conn->prepare("INSERT INTO reservations 
        (user_id, lot_id, contact_number, birth_date, buyer_address, payment_proof, valid_id_file, selfie_with_id, status) 
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PENDING')");
    
    $stmt->bind_param("iissssss", $user_id, $lot_id, $contact, $birth, $address, $proof_file, $valid_id_file, $selfie_id_file);
    
    if($stmt->execute()){
        $conn->query("UPDATE lots SET status='RESERVED' WHERE id='$lot_id'");
        header("Location: index.php?msg=verification_submitted");
    } else {
        echo "Error: " . $conn->error;
    }
}

// --- ADMIN ACTIONS ---

if(isset($_POST['action']) && $_POST['action'] == 'approve_res'){
    $res_id = $_POST['res_id'];
    $lot_id = $_POST['lot_id'];
    $admin_id = $_SESSION['user_id'];
    
    // 1. Update Reservation and Lot Status
    $conn->query("UPDATE reservations SET status='APPROVED' WHERE id='$res_id'");
    $conn->query("UPDATE lots SET status='SOLD' WHERE id='$lot_id'");
    
    // 2. Fetch Lot Details for Financial Entry
    $lot_data = $conn->query("SELECT block_no, lot_no, total_price FROM lots WHERE id='$lot_id'")->fetch_assoc();
    $amount = $lot_data['total_price'];
    $desc = "Payment for Lot (Block {$lot_data['block_no']} Lot {$lot_data['lot_no']}) - Res#$res_id";

    // 3. Ensure 'Lot Sales' Category Exists or get its ID
    $catQuery = $conn->query("SELECT id FROM accounting_categories WHERE name='Lot Sales' LIMIT 1");
    if($catQuery && $catQuery->num_rows > 0){
        $cat_id = $catQuery->fetch_assoc()['id'];
    } else {
        // Fallback if category was deleted/missing
        $conn->query("INSERT INTO accounting_categories (name, group_name, type) VALUES ('Lot Sales', 'Income', 'INCOME')");
        $cat_id = $conn->insert_id;
    }

    // Ensure 'General Operations' Project Exists
    $projQuery = $conn->query("SELECT id FROM projects LIMIT 1");
    if($projQuery && $projQuery->num_rows > 0){
        $proj_id = $projQuery->fetch_assoc()['id'];
    } else {
        $conn->query("INSERT INTO projects (name) VALUES ('General Operations')");
        $proj_id = $conn->insert_id;
    }

    // 4. Generate OR Number and Insert Transaction
    $or_number = generateORNumber($conn);
    $date = date('Y-m-d');
    $type = 'INCOME';

    $stmt = $conn->prepare("INSERT INTO transactions (or_number, transaction_date, type, category_id, project_id, amount, description, user_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->bind_param("sssiidsi", $or_number, $date, $type, $cat_id, $proj_id, $amount, $desc, $admin_id);
    
    if($stmt->execute()){
        // 5. Log Activity
        logActivity($conn, $admin_id, "Approved Reservation & Recorded Income", "Res ID: $res_id | Amount: ₱" . number_format($amount, 2));
    }
    
    // Redirect back
    header("Location: reservation.php?status=PENDING&msg=approved");
    exit();
}

if(isset($_POST['action']) && $_POST['action'] == 'reject_res'){
    $res_id = $_POST['res_id'];
    $admin_id = $_SESSION['user_id'];
    
    $row = $conn->query("SELECT lot_id FROM reservations WHERE id='$res_id'")->fetch_assoc();
    $lot_id = $row['lot_id'];
    
    $conn->query("UPDATE reservations SET status='REJECTED' WHERE id='$res_id'");
    $conn->query("UPDATE lots SET status='AVAILABLE' WHERE id='$lot_id'");
    
    logActivity($conn, $admin_id, "Rejected Reservation", "Res ID: $res_id was rejected.");
    
    // Redirect back
    header("Location: reservation.php?status=PENDING&msg=rejected");
    exit();
}
?>