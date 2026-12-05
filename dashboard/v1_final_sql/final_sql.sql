-- WARNING: This schema is for context only and is not meant to be run.
-- Table order and constraints may not be valid for execution.

CREATE TABLE public.youth_records (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  full_name text NOT NULL,
  barangay text,
  age integer NOT NULL CHECK (age >= 15 AND age <= 30),
  sex text CHECK (sex = ANY (ARRAY['Male'::text, 'Female'::text])),
  category text NOT NULL DEFAULT 'Not set'::text CHECK (category = ANY (ARRAY['ISY'::text, 'OSY'::text, 'Graduated'::text, 'Not set'::text])),
  employment_status text NOT NULL DEFAULT 'Not set'::text CHECK (employment_status = ANY (ARRAY['Employed'::text, 'Unemployed'::text, 'Not set'::text])),
  skills text,
  interests text,
  created_by uuid,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  updated_at timestamp with time zone NOT NULL DEFAULT now(),
  mobile_number text CHECK (mobile_number ~ '^09\d{9}$'::text),
  auth_user_id uuid,
  religion text,
  civil_status text CHECK (civil_status IS NULL OR (civil_status = ANY (ARRAY['Single'::text, 'Married'::text, 'Widowed'::text, 'Separated'::text]))),
  date_of_birth date,
  father_name text,
  mother_name text,
  siblings text,
  school_last_attended text,
  work_experience text,
  membership_orgs text,
  address text,
  CONSTRAINT youth_records_pkey PRIMARY KEY (id),
  CONSTRAINT youth_records_created_by_fkey FOREIGN KEY (created_by) REFERENCES auth.users(id)
);
CREATE TABLE public.training_programs (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  name text NOT NULL,
  status text NOT NULL DEFAULT 'Upcoming'::text CHECK (status = ANY (ARRAY['Upcoming'::text, 'Active'::text, 'Completed'::text, 'Inactive'::text])),
  slots integer NOT NULL DEFAULT 0,
  start_date date,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  description text,
  end_date date,
  location text,
  min_age integer CHECK (min_age IS NULL OR min_age >= 0),
  max_age integer CHECK (max_age IS NULL OR max_age >= 0),
  education_requirement text,
  focus_skill text,
  latitude double precision,
  longitude double precision,
  start_time time without time zone,
  end_time time without time zone,
  CONSTRAINT training_programs_pkey PRIMARY KEY (id)
);
CREATE TABLE public.activity_log (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  actor_id uuid,
  actor_name text,
  action text NOT NULL,
  color text NOT NULL DEFAULT 'blue'::text CHECK (color = ANY (ARRAY['blue'::text, 'gold'::text, 'green'::text, 'red'::text])),
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT activity_log_pkey PRIMARY KEY (id),
  CONSTRAINT activity_log_actor_id_fkey FOREIGN KEY (actor_id) REFERENCES auth.users(id)
);
CREATE TABLE public.training_enrollments (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  youth_id uuid NOT NULL,
  program_id uuid NOT NULL,
  status text NOT NULL DEFAULT 'ongoing'::text CHECK (status = ANY (ARRAY['ongoing'::text, 'completed'::text, 'dropped'::text])),
  enrolled_at timestamp with time zone NOT NULL DEFAULT now(),
  updated_at timestamp with time zone NOT NULL DEFAULT now(),
  created_by uuid,
  CONSTRAINT training_enrollments_pkey PRIMARY KEY (id),
  CONSTRAINT training_enrollments_youth_id_fkey FOREIGN KEY (youth_id) REFERENCES public.youth_records(id),
  CONSTRAINT training_enrollments_program_id_fkey FOREIGN KEY (program_id) REFERENCES public.training_programs(id),
  CONSTRAINT training_enrollments_created_by_fkey FOREIGN KEY (created_by) REFERENCES auth.users(id)
);
CREATE TABLE public.recommendation_analysis_runs (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  created_by uuid NOT NULL,
  recommendations jsonb NOT NULL,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT recommendation_analysis_runs_pkey PRIMARY KEY (id),
  CONSTRAINT recommendation_analysis_runs_created_by_fkey FOREIGN KEY (created_by) REFERENCES auth.users(id)
);
CREATE TABLE public.training_invitations (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  program_id uuid NOT NULL,
  youth_id uuid NOT NULL,
  status text NOT NULL DEFAULT 'pending'::text CHECK (status = ANY (ARRAY['pending'::text, 'accepted'::text, 'declined'::text, 'cancelled'::text])),
  invited_by uuid,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  responded_at timestamp with time zone,
  CONSTRAINT training_invitations_pkey PRIMARY KEY (id),
  CONSTRAINT training_invitations_program_id_fkey FOREIGN KEY (program_id) REFERENCES public.training_programs(id),
  CONSTRAINT training_invitations_youth_id_fkey FOREIGN KEY (youth_id) REFERENCES public.youth_records(id)
);
CREATE TABLE public.recommendation_pair_verdicts (
  program_id uuid NOT NULL,
  youth_id uuid NOT NULL,
  fingerprint text NOT NULL,
  verdict jsonb NOT NULL,
  model text,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT recommendation_pair_verdicts_pkey PRIMARY KEY (program_id, youth_id, fingerprint),
  CONSTRAINT recommendation_pair_verdicts_program_id_fkey FOREIGN KEY (program_id) REFERENCES public.training_programs(id),
  CONSTRAINT recommendation_pair_verdicts_youth_id_fkey FOREIGN KEY (youth_id) REFERENCES public.youth_records(id)
);
CREATE TABLE public.training_waitlist (
  id uuid NOT NULL DEFAULT gen_random_uuid(),
  program_id uuid NOT NULL,
  youth_id uuid NOT NULL,
  created_by uuid,
  created_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT training_waitlist_pkey PRIMARY KEY (id),
  CONSTRAINT training_waitlist_program_id_fkey FOREIGN KEY (program_id) REFERENCES public.training_programs(id),
  CONSTRAINT training_waitlist_youth_id_fkey FOREIGN KEY (youth_id) REFERENCES public.youth_records(id),
  CONSTRAINT training_waitlist_created_by_fkey FOREIGN KEY (created_by) REFERENCES auth.users(id)
);
CREATE TABLE public.youth_archive (
  id uuid NOT NULL,
  full_name text,
  barangay text,
  age integer,
  mobile_number text,
  auth_user_id uuid,
  record jsonb NOT NULL,
  enrollments jsonb NOT NULL DEFAULT '[]'::jsonb,
  archive_reason text NOT NULL DEFAULT 'Aged out'::text,
  archived_at timestamp with time zone NOT NULL DEFAULT now(),
  CONSTRAINT youth_archive_pkey PRIMARY KEY (id)
);