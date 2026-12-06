import React, { useEffect, useState } from "react";
import { Eye, EyeOff } from "lucide-react";
/** Labels and reveal controls remain separate, keyboard/touch accessible and never persist a password. */
export default function PasswordField({
  id,
  label,
  error,
  value,
  ...input
}: { id: string; label: string; error?: string; value: string } & Omit<
  React.InputHTMLAttributes<HTMLInputElement>,
  "type" | "value" | "id"
>) {
  const [visible, setVisible] = useState(false);
  useEffect(() => {
    if (!value) setVisible(false);
  }, [value]);
  return (
    <div className="form-group">
      <label htmlFor={id}>{label}</label>
      <div style={{ position: "relative" }}>
        <input
          {...input}
          id={id}
          value={value}
          type={visible ? "text" : "password"}
          aria-invalid={!!error}
          aria-describedby={error ? `${id}-error` : undefined}
          style={{
            ...input.style,
            paddingRight: 52,
            minHeight: 44,
            width: "100%",
          }}
        />
        <button
          type="button"
          aria-label={`${visible ? "Hide" : "Show"} ${label.toLowerCase()}`}
          aria-pressed={visible}
          onClick={() => setVisible(!visible)}
          style={{
            position: "absolute",
            right: 0,
            top: 0,
            bottom: 0,
            width: 44,
            minHeight: 44,
            display: "grid",
            placeItems: "center",
            background: "transparent",
            border: 0,
            color: "var(--tsl-text-muted)",
            cursor: "pointer",
          }}
        >
          {visible ? (
            <EyeOff size={18} aria-hidden="true" />
          ) : (
            <Eye size={18} aria-hidden="true" />
          )}
        </button>
      </div>
      {error && (
        <p className="field-error" id={`${id}-error`} role="alert">
          {error}
        </p>
      )}
    </div>
  );
}
