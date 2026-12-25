<?php

return [
    // Authentication Messages
    'registration_successful' => 'Registration successful. Please check your email for OTP verification.',
    'account_verified' => 'Account verified successfully.',
    'login_successful' => 'Login successful.',
    'logout_successful' => 'Logged out successfully.',
    'token_refreshed' => 'Token refreshed successfully.',
    'account_deleted' => 'Account deleted successfully.',
    'password_reset_successful' => 'Password reset successfully. You can now login with your new password.',
    'otp_sent' => 'If the email exists, an OTP has been sent to your email address.',

    // Error Messages
    'customer_not_found' => 'Customer not found.',
    'invalid_credentials' => 'Invalid email or password.',
    'account_not_verified' => 'Account is not verified. Please verify your email first.',
    'otp_invalid' => 'Invalid or expired OTP.',
    'email_already_exists' => 'The email has already been taken.',
    'validation_failed' => 'Validation failed.',
    'unauthorized' => 'Unauthorized. Please login first.',
    'server_error' => 'An error occurred. Please try again later.',

    // Field Labels
    'id' => 'ID',
    'name' => 'Name',
    'email' => 'Email',
    'phone' => 'Phone',
    'country_code' => 'Country Code',
    'birthdate' => 'Birthdate',
    'avatar' => 'Avatar',
    'foodics_customer_id' => 'Foodics Customer ID',
    'is_verified' => 'Is Verified',
    'verified' => 'Verified',
    'unverified' => 'Unverified',
    'created_at' => 'Created At',
    'updated_at' => 'Updated At',

    // Foodics Errors
    'foodics_unauthorized' => 'Foodics authentication failed. Please check your credentials.',
    'foodics_forbidden' => 'Access forbidden to Foodics resource.',
    'foodics_not_found' => 'Resource not found in Foodics.',
    'foodics_validation' => 'Foodics validation error.',
    'foodics_rate_limit' => 'Too many requests to Foodics. Please retry later.',
    'foodics_server_error' => 'Foodics server error. Please try again later.',
    'foodics_maintenance' => 'Foodics is currently under maintenance.',
    'foodics_timeout' => 'Request to Foodics timed out.',
    'foodics_mapping_error' => 'Error mapping Foodics data to local model.',

    // Cart & Order Messages
    'cart_initialized' => 'Cart initialized successfully.',
    'item_added' => 'Item added to cart.',
    'item_updated' => 'Item updated.',
    'item_removed' => 'Item removed from cart.',
    'promo_applied' => 'Promo code applied successfully.',
    'promo_removed' => 'Promo code removed.',
    'cart_abandoned' => 'Cart marked as abandoned.',
    'cart_empty' => 'Cart is empty.',
    'cart_not_found' => 'Cart not found.',
    'invalid_promo_code' => 'Invalid or expired promo code.',
    'minimum_order_not_met' => 'Minimum order amount not met.',
    'order_created' => 'Order created successfully.',
    'cart_recreated' => 'Cart recreated from order.',

    // QR Receipt Messages
    'receipt_submitted' => 'Receipt submitted successfully.',

    // Error Messages
    'product_not_found' => 'Product not found.',
    'order_not_found' => 'Order not found.',

    // Secret menu
    'app_only_product' => 'This item is only available in the Kippis app.',

    // Rewards wallet
    'wallet_item_counter_only' => 'Show this gift\'s QR code at the counter; it can\'t be used in the app cart.',

    // Partner codes / birthdate lock
    'partner_code_invalid' => 'That code is not valid.',
    'signup_code_invalid' => 'That code is not valid.',
    'partner_code_already_set' => 'A partner code is already set on your account.',
    'partner_code_set' => 'Partner code added.',
    'birthdate_locked' => 'Birthday can\'t be changed; contact support.',

    // Payments
    'apple_pay_payment_failed' => 'This payment didn\'t go through. Please try again or use another payment method.',
    'payment_in_progress' => 'A payment for this cart is already being processed. Please wait a few minutes and check your orders before you try again.',
    'payment_unconfirmed' => 'We couldn\'t confirm your payment with the bank. Check your orders before you try again, or contact us.',
    'payment_gateway_error' => 'We couldn\'t reach the bank. Please try again.',

    // Kiosk card terminal
    'terminal_disabled' => 'Card payment on the terminal is not available here.',
    'terminal_needs_card' => 'Payment on the terminal needs the card payment method.',
    'terminal_zero_total' => 'This order has nothing to pay by card.',
    'idempotency_key_required' => 'The Idempotency-Key header is required.',
    'order_already_paid' => 'This order is already paid.',
    'payment_unresolved' => 'A card payment for this order has no clear answer yet. Check the terminal first.',
    'order_not_payable' => 'This order can no longer be paid here.',
    'card_check_at_cashier' => 'The card payment for this order was unclear. Please pay at the cashier.',
    'attempt_not_found' => 'Payment attempt not found.',
    'attempt_id_in_use' => 'This attempt id belongs to another order.',
];
