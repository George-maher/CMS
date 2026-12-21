INSERT INTO users (name, email, password, role, is_active, church_id, stage_id, class_id) VALUES 
('Platform Admin', 'platformadmin@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'platform_admin', true, 1, null, null),
('General Secretary', 'gs@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'admin', true, 1, null, null),
('Assistant General Secretary', 'ags@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'assistant_general_secretary', true, 1, null, null),
('Stage Admin', 'sa@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'stage_admin', true, 1, 1, null),
('Assistant Stage Admin', 'asa@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'assistant_stage_admin', true, 1, 1, null),
('Stage Secretary', 'ss@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'stage_secretary', true, 1, 1, null),
('Servant', 'servant@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'servant', true, 1, 1, 1),
('Member', 'member@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'member', true, 1, 1, 1),
('Legacy AssistantAdmin', 'legacy@test.com', '\$2y\$10\$n9QgUuGZFV1lYdXW3pZ.sepqihO7b9GZB8JJqJ.J5GKT2VLQ4fBhm', 'assistant_admin', true, 1, null, null);