-- Optional upgrade: Thai-friendly full-text search (MySQL เท่านั้น)
--
-- MySQL default full-text parser ตัดคำตามช่องว่าง ทำให้ค้นหาภาษาไทย
-- (ซึ่งเขียนติดกันไม่มีช่องว่าง) ผ่าน MATCH...AGAINST แทบไม่เจอ
-- ngram parser แก้ปัญหานี้โดยตัดคำเป็น bigram
--
-- ข้อกำหนด:
--   - MySQL 5.7.6 ขึ้นไปเท่านั้น — MariaDB ไม่รองรับ ngram parser ห้ามรันไฟล์นี้บน MariaDB
--   - index จะมีขนาดใหญ่ขึ้น และการ rebuild ใช้เวลาตามปริมาณข้อมูล
--   - ถ้าไม่รัน ระบบยังใช้งานได้ปกติ (มี LIKE fallback ในโค้ดอยู่แล้ว
--     แต่ไม่มี relevance ranking สำหรับภาษาไทย)
--
-- วิธีรัน (จาก repo root):
--   mysql -u root -p mcp_kb < db/upgrade_fulltext_ngram.sql

ALTER TABLE snippets
    DROP INDEX ft_snippets,
    ADD FULLTEXT INDEX ft_snippets (name, content, tags) WITH PARSER ngram;

ALTER TABLE knowledge
    DROP INDEX ft_knowledge,
    ADD FULLTEXT INDEX ft_knowledge (title, content, tags) WITH PARSER ngram;

ALTER TABLE patterns
    DROP INDEX ft_patterns,
    ADD FULLTEXT INDEX ft_patterns (name, title, description, tags) WITH PARSER ngram;

ALTER TABLE global_memory
    DROP INDEX ft_global_memory,
    ADD FULLTEXT INDEX ft_global_memory (key_name, value, tags) WITH PARSER ngram;
