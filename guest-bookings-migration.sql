-- Run once in Supabase SQL Editor after the original database.sql.
-- This allows bookings without a customer account.
alter table public.rental_bookings
  alter column user_id drop not null;

alter table public.rental_bookings
  add column if not exists guest_name text not null default '',
  add column if not exists guest_email text not null default '',
  add column if not exists guest_phone text not null default '';
