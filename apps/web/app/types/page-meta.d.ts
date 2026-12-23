declare module '#app' {
  interface PageMeta {
    /** 'required' (default): signed in. 'guest': only signed out (sign-in, sign-up). 'public': anyone. */
    auth?: 'required' | 'guest' | 'public'
    /** The words beside the form on the sign-in pages (layouts/auth.vue); a page can also change them while it is open. */
    authPanel?: 'signUp' | 'twoFactor' | 'invite'
    /** On a phone the sign-in layout shows the mark in the header, not above the title (a page that opens with its own sign). */
    authTopLogo?: boolean
  }
}

export {}
