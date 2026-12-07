-- Major and minor change requests (S-R24 to S-R30, A-R37 to A-R40). A student declares, changes or drops a
-- major or minor by submitting a request; a Read-Write admin approves or rejects it, and only an approval
-- changes Student_Major / Student_Minor. from_ID and to_ID hold a Major or Minor ID depending on request_Type.
-- Safe to run more than once.
USE `campus_connect`;
CREATE TABLE IF NOT EXISTS Program_Change_Request (
    request_ID INT NOT NULL AUTO_INCREMENT,
    student_ID INT NOT NULL,
    request_Type ENUM('Add major', 'Change major', 'Drop major', 'Add minor', 'Change minor', 'Drop minor') NOT NULL,
    from_ID VARCHAR(10) NULL,
    to_ID VARCHAR(10) NULL,
    status ENUM('Pending', 'Approved', 'Rejected', 'Cancelled') NOT NULL DEFAULT 'Pending',
    requested_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reviewed_By INT NULL,
    reviewed_At TIMESTAMP NULL,
    PRIMARY KEY (request_ID),
    FOREIGN KEY (student_ID) REFERENCES Student(student_ID) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_By) REFERENCES Admin(admin_ID)
);
