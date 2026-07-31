-- Run this once in Supabase -> SQL Editor.
-- It adds a "profiles" table that stores the one thing Supabase Auth
-- doesn't: which of the two MSWDO roles each signed-up user has.

-- 1. Table -------------------------------------------------------------
create table if not exists public.profiles (
  id uuid primary key references auth.users (id) on delete cascade,
  full_name text not null,
  role text not null check (role in ('focal_person', 'mswdo_head')),
  status text not null default 'active' check (status in ('active', 'inactive')),
  created_at timestamptz not null default now()
);

comment on table public.profiles is
  'One row per MSWDO staff account. role decides which dashboard login.php sends the user to; status lets the MSWDO Head deactivate an account without deleting it.';

alter table public.profiles enable row level security;

-- 2. Policies ------------------------------------------------------------

-- A signed-in user may read their OWN row. This is the only policy
-- login_process.php actually depends on (it's what lets the app learn
-- the caller's role right after they authenticate).
create policy "Users can read their own profile"
  on public.profiles for select
  using (auth.uid() = id);

-- Helper function so the "head can read everyone" policy below doesn't
-- recurse into profiles' own RLS while checking the caller's role.
-- SECURITY DEFINER makes the function's internal query bypass RLS,
-- which is what avoids the recursion.
create or replace function public.is_mswdo_head()
returns boolean
language sql
security definer
set search_path = public
as $$
  select exists (
    select 1 from public.profiles
    where id = auth.uid() and role = 'mswdo_head'
  );
$$;

-- Optional, but needed once you build the "Manage User Accounts" screen
-- from the use-case diagram: lets an MSWDO Head list every staff member.
create policy "Heads can read all profiles"
  on public.profiles for select
  using (public.is_mswdo_head());

-- Optional: let a Head update role/status on other accounts (account
-- management). Left commented out until that screen exists, so a
-- freshly-created project doesn't grant more than login.php needs today.
-- create policy "Heads can update any profile"
--   on public.profiles for update
--   using (public.is_mswdo_head());

-- 3. Creating your first two accounts -------------------------------------
-- profiles.id must match a real auth.users.id, so create the auth user
-- FIRST, then add its matching profile row:
--
--   Supabase Dashboard -> Authentication -> Users -> Add user
--     (set email + a temporary password, then share it with the staff
--      member out of band -- e.g. in person or by phone, not email)
--
-- Then copy the UUID Supabase assigns and run something like:
--
-- insert into public.profiles (id, full_name, role) values
--   ('paste-the-auth-user-uuid-here', 'Karla Jane J. Capuyan', 'focal_person');
--
-- insert into public.profiles (id, full_name, role) values
--   ('paste-the-auth-user-uuid-here', 'MSWDO Head Full Name', 'mswdo_head');
