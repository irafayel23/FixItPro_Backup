ALTER TABLE booking_scheduling_preferences
    MODIFY scheduling_mode ENUM('specific','preferred_period','next_available','urgent') NOT NULL,
    MODIFY preferred_period ENUM('morning','afternoon','anytime','evening') DEFAULT NULL;
