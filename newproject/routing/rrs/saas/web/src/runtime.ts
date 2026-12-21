export const isHosted = import.meta.env.VITE_DEPLOYMENT_ENV === "hosted";
export const registrationEnabled =
  import.meta.env.VITE_REGISTRATION_ENABLED !== "false";

export const fixedCodeRegistration =
  import.meta.env.VITE_REGISTRATION_MODE === "fixed";
