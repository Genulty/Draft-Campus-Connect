-- Lets a student submit a personal/alternate recovery email when they cannot reach their
-- @campus.edu Login inbox (e.g. a locked account); a Read-Write admin reviews it, and an
-- Approved email is used for every future forgot-password code until the student submits a
-- different one, which resets review to Pending. One row per student -- a new submission
-- overwrites the prior email/status rather than keeping a history of past requests.
CREATE TABLE IF NOT EXISTS Student_Recovery_Email (
    student_ID INT NOT NULL,
    email VARCHAR(100) NOT NULL,
    status ENUM('Pending', 'Approved', 'Rejected') NOT NULL DEFAULT 'Pending',
    requested_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_By INT NULL,
    reviewed_At TIMESTAMP NULL,
    PRIMARY KEY (student_ID),
    FOREIGN KEY (student_ID) REFERENCES Student(student_ID) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_By) REFERENCES Admin(admin_ID)
);
