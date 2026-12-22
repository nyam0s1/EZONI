<?php
session_start();
require_once __DIR__ . '/includes/functions.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Register - Ezoni Farm</title>
    <link rel="stylesheet" href="CSS/style.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css">
    
    <link rel="icon" type="image/png" href="images/logo.png">
    <link rel="apple-touch-icon" href="images/logo.png">
</head>
<body class="login-body">
    <div class="login-container" style="text-align: center;">
        
        <img src="images/logo.png" alt="Ezoni Farm Logo" style="width: 100px; height: 100px; border-radius: 50%; margin-bottom: 15px; border: 3px solid #2196F3; padding: 2px;">
        
        <h2 style="margin-bottom: 20px; color: #fff;">Join Ezoni Farm</h2>
        
        <?php if(isset($_GET['error'])): ?>
            <div style="background: rgba(255, 75, 75, 0.2); color: #ff4b4b; padding: 10px; border-radius: 5px; margin-bottom: 15px;">
                ⚠️ <?php echo escape($_GET['error']); ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="auth_handler.php" style="display: flex; flex-direction: column; gap: 15px; text-align: left;">
            <?php echo csrf_field(); ?>
            <input type="hidden" name="action" value="register"> 
            
            <input type="text" name="username" placeholder="Username" maxlength="100" required autocomplete="off">
            <input type="email" name="email" placeholder="Email Address" maxlength="254" required>
            
            <div class="password-wrapper" style="margin-bottom: 0;">
                <input type="password" name="password" placeholder="Create Password (8+ characters)" minlength="8" maxlength="72" required>
                <button type="button" class="toggle-password-btn" onclick="togglePassword(this)">
                    <i class="fas fa-eye"></i>
                </button>
            </div>

            <div class="password-wrapper" style="margin-bottom: 10px;">
                <input type="password" name="confirm_password" placeholder="Confirm Password" minlength="8" maxlength="72" required>
                <button type="button" class="toggle-password-btn" onclick="togglePassword(this)">
                    <i class="fas fa-eye"></i>
                </button>
            </div>
            
            <button type="submit" style="background-color: #2196F3; font-size: 1rem; margin-top: 10px;">Create Account</button>
        </form>

        <p style="margin-top: 20px; color: #ccc;">
            Already have an account? <a href="index.php" style="color: #4CAF50; text-decoration: none;">Login here</a>
        </p>
    </div>

    <script>
        function togglePassword(btn) {
            // Select the input that is strictly the previous sibling
            const input = btn.previousElementSibling;
            const icon = btn.querySelector('i');
            
            if (input.type === "password") {
                input.type = "text";
                icon.classList.remove('fa-eye');
                icon.classList.add('fa-eye-slash');
            } else {
                input.type = "password";
                icon.classList.remove('fa-eye-slash');
                icon.classList.add('fa-eye');
            }
        }
    </script>
</body>
</html>