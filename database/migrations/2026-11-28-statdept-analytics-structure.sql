-- Structure only. No account promotions, academic data or institutional privacy policy.
CREATE TABLE IF NOT EXISTS Stat_Analytics_Policy (
 policy_ID TINYINT PRIMARY KEY,
 minimum_Cell_Size SMALLINT UNSIGNED NOT NULL CHECK(minimum_Cell_Size BETWEEN 2 AND 50),
 is_Proposed BOOLEAN NOT NULL DEFAULT TRUE,
 policy_Note VARCHAR(255) NOT NULL,
 CHECK(policy_ID=1)
);
CREATE TABLE IF NOT EXISTS Stat_Report_Definition (
 report_Key VARCHAR(40) PRIMARY KEY,
 report_Title VARCHAR(100) NOT NULL,
 description VARCHAR(500) NOT NULL,
 publication_State ENUM('Draft','Published') NOT NULL DEFAULT 'Draft',
 revision INT UNSIGNED NOT NULL DEFAULT 1,
 updated_By INT NOT NULL,
 updated_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
 FOREIGN KEY(updated_By) REFERENCES Stat_Dept_Member(stat_dept_ID)
);
CREATE TABLE IF NOT EXISTS Stat_Report_Log (
 log_ID BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
 stat_dept_ID INT NOT NULL,
 report_Key VARCHAR(40) NOT NULL,
 action VARCHAR(30) NOT NULL,
 filters_JSON JSON NOT NULL,
 displayed_Rows INT UNSIGNED NOT NULL,
 suppression_Threshold SMALLINT UNSIGNED NULL,
 created_At TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
 FOREIGN KEY(stat_dept_ID) REFERENCES Stat_Dept_Member(stat_dept_ID)
);
