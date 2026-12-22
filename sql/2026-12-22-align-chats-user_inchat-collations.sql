-- Align join collations around `chats` and `user_inchat` (MariaDB 11.2).
--
-- Problem: chats.id is latin1_swedish_ci (table default) while
-- user_inchat.cid is utf8mb3_spanish_ci. Comparing the two forces a
-- per-row conversion on the chats side, so the optimizer cannot use
-- the index on chats.id and falls back to a BNL join
-- (170K x 119K rows: a simple COUNT took ~30 minutes).
--
-- Fix: convert the hot tables and the FK children of chats.id to
-- utf8mb4 / utf8mb4_general_ci, the convention already used by the
-- newer tables (raid, reports, user_verify, vote_question, ...).
-- Converted data is ASCII or valid utf8mb3, so all conversions are
-- lossless.
--
-- Affected code path: Main::sobrantes() and ad-hoc orphan checks
-- (user_inchat LEFT JOIN chats ON chats.id = user_inchat.cid).
--
-- chat_ban.chat, pole.cid and user_admins.gid have FKs to chats.id
-- and MariaDB refuses to convert either side while an FK exists
-- (errno 1832/1833, even with FOREIGN_KEY_CHECKS=0), so the FKs are
-- dropped first and re-added with the same rules afterwards.
--
-- Apply with:
--   mariadb profesoroak < sql/2026-12-22-align-chats-user_inchat-collations.sql

ALTER TABLE chat_ban DROP FOREIGN KEY chat_ban_ibfk_1;
ALTER TABLE pole DROP FOREIGN KEY pole_ibfk_2;
ALTER TABLE user_admins DROP FOREIGN KEY user_admins_ibfk_1;

ALTER TABLE chats
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

ALTER TABLE user_inchat
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

ALTER TABLE chat_ban
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

ALTER TABLE pole
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

ALTER TABLE user_admins
    CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci;

ALTER TABLE chat_ban
    ADD CONSTRAINT chat_ban_ibfk_1 FOREIGN KEY (chat) REFERENCES chats (id)
    ON DELETE CASCADE ON UPDATE CASCADE;

ALTER TABLE pole
    ADD CONSTRAINT pole_ibfk_2 FOREIGN KEY (cid) REFERENCES chats (id)
    ON DELETE CASCADE ON UPDATE SET NULL;

ALTER TABLE user_admins
    ADD CONSTRAINT user_admins_ibfk_1 FOREIGN KEY (gid) REFERENCES chats (id)
    ON DELETE CASCADE ON UPDATE CASCADE;

-- Verify afterwards: the join plan must show eq_ref/ref on chats,
-- not "Using join buffer (BNL join)":
--
--   EXPLAIN SELECT 'orphan_rows', COUNT(*)
--   FROM user_inchat ui
--   LEFT JOIN chats c ON c.id = ui.cid
--   WHERE c.id IS NULL;