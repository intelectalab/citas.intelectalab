import { describe, expect, it } from 'vitest';
import { useState } from 'react';
import { render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { fieldFor, firstErrorTarget, installFormErrorFocus, reportFieldErrors } from '@/lib/formErrorFocus';

describe('Buscar el campo con error', () => {
  it('encuentra el campo por nombre, id o data-field', () => {
    document.body.innerHTML = '<form><input name="phone"><input id="email"><div data-field="branch_id"><div role="combobox" tabindex="0"></div></div></form>';
    expect(fieldFor(document, 'phone')?.getAttribute('name')).toBe('phone');
    expect(fieldFor(document, 'email')?.id).toBe('email');
    expect(fieldFor(document, 'branch_id')?.getAttribute('role')).toBe('combobox');
    expect(fieldFor(document, 'items.0.qty')).toBeNull();
  });

  it('prefiere el campo del servidor, luego el marcado inválido y al final el aviso', () => {
    document.body.innerHTML = '<p role="alert">Revisa los datos</p><input aria-invalid="true" name="last_name"><input name="phone">';
    expect(firstErrorTarget(document, ['phone'])?.getAttribute('name')).toBe('phone');
    expect(firstErrorTarget(document)?.getAttribute('name')).toBe('last_name');
    document.body.innerHTML = '<p role="alert">Revisa los datos</p>';
    expect(firstErrorTarget(document)?.getAttribute('role')).toBe('alert');
    document.body.innerHTML = '';
  });
});

function Form({ server }: { server?: boolean }) {
  const [error, setError] = useState('');
  const [invalid, setInvalid] = useState(false);
  return (
    <form onSubmit={(e) => {
      e.preventDefault();
      if (server) {
        reportFieldErrors(['phone']);
        setTimeout(() => setError('El teléfono ya está registrado.'), 10);
        return;
      }
      setInvalid(true);
    }}>
      <input aria-label="Nombre" name="name" />
      <input aria-label="Teléfono" name="phone" aria-invalid={invalid ? true : undefined} />
      {error && <p role="alert">{error}</p>}
      <button type="submit">Guardar</button>
    </form>
  );
}

describe('Al enviar un formulario con errores', () => {
  installFormErrorFocus();

  it('lleva el foco al primer campo marcado con error', async () => {
    render(<Form />);
    await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('textbox', { name: 'Teléfono' })));
  });

  it('con un error 422 del servidor va al campo que el servidor señaló', async () => {
    render(<Form server />);
    await userEvent.click(screen.getByRole('button', { name: 'Guardar' }));
    await waitFor(() => expect(document.activeElement).toBe(screen.getByRole('textbox', { name: 'Teléfono' })));
  });
});

describe('Campos obligatorios sin el globo del navegador', () => {
  it('muestra el aviso propio debajo del campo, enfoca el primero y lo quita al escribir', async () => {
    installFormErrorFocus();
    render(
      <form noValidate={false} onSubmit={(e) => e.preventDefault()}>
        <input aria-label="Nombre" name="name" required />
        <input aria-label="Correo" name="email" type="email" required />
        <button type="submit">Guardar</button>
      </form>,
    );
    const user = userEvent.setup();
    await user.type(screen.getByLabelText('Correo'), 'no-es-correo');
    await user.click(screen.getByRole('button', { name: 'Guardar' }));

    const name = screen.getByLabelText('Nombre');
    expect(name.getAttribute('aria-invalid')).toBe('true');
    expect(document.getElementById(name.getAttribute('aria-describedby') ?? '')?.textContent).toBe('Completa este dato.');
    expect(screen.getByText('Escribe un correo válido, por ejemplo nombre@correo.com.')).toBeTruthy();
    await waitFor(() => expect(document.activeElement).toBe(name));

    await user.type(name, 'Ana');
    expect(name.getAttribute('aria-invalid')).toBeNull();
    expect(screen.queryByText('Completa este dato.')).toBeNull();
  });
});
