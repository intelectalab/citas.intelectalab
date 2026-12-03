import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const ts = createRequire(join(root, 'apps', 'web', 'package.json'))('typescript');

const args = process.argv.slice(2);
if (!args.length) {
  console.error('Uso: node scripts/tipos-a-contrato.mjs archivo.ts:Tipo,Tipo[=Nombre] [otro.ts:Tipo] ...');
  process.exit(1);
}

const perFile = new Map();
const global = new Map();
const decls = [];
let current = '';
for (const arg of args) {
  const at = arg.lastIndexOf(':');
  const file = resolve(arg.slice(0, at));
  const source = ts.createSourceFile(file, readFileSync(file, 'utf8'), ts.ScriptTarget.Latest, true);
  const local = new Map();
  source.forEachChild((node) => {
    if ((ts.isInterfaceDeclaration(node) || ts.isTypeAliasDeclaration(node)) && node.name) local.set(node.name.text, node);
  });
  for (const item of arg.slice(at + 1).split(',').filter(Boolean)) {
    const [name, rename] = item.split('=');
    if (!local.has(name)) {
      console.error(`No encontré ${name} en ${file}`);
      process.exit(1);
    }
    if (!perFile.has(file)) perFile.set(file, new Map());
    perFile.get(file).set(name, rename || name);
    global.set(name, global.has(name) ? null : rename || name);
    decls.push([file, name, rename || name, local.get(name)]);
  }
  for (let i = 0; i < decls.length; i++) {
    if (decls[i][0] !== file) continue;
    const visit = (n) => {
      if (ts.isTypeReferenceNode(n)) {
        const name = n.typeName.getText();
        if (local.has(name) && !perFile.get(file).has(name) && !global.has(name)) {
          perFile.get(file).set(name, name);
          global.set(name, name);
          decls.push([file, name, name, local.get(name)]);
          console.error(`Agregado de ${file}: ${name}`);
        }
      }
      n.forEachChild(visit);
    };
    decls[i][3].forEachChild(visit);
  }
}

const unknown = new Set();
const target = (name) => perFile.get(current)?.get(name) ?? global.get(name) ?? null;
const ref = (name) => ({ $ref: `#/components/schemas/${target(name)}` });

const literal = (node) => {
  if (ts.isLiteralTypeNode(node)) {
    const l = node.literal;
    if (ts.isStringLiteral(l)) return { type: 'string', value: l.text };
    if (ts.isNumericLiteral(l)) return { type: 'number', value: Number(l.text) };
    if (ts.isPrefixUnaryExpression(l) && l.operator === ts.SyntaxKind.MinusToken && ts.isNumericLiteral(l.operand)) return { type: 'number', value: -Number(l.operand.text) };
    if (l.kind === ts.SyntaxKind.TrueKeyword) return { type: 'boolean', value: true };
    if (l.kind === ts.SyntaxKind.FalseKeyword) return { type: 'boolean', value: false };
    if (l.kind === ts.SyntaxKind.NullKeyword) return { type: 'null' };
  }
  return null;
};

const nullable = (schema) => (schema.$ref ? { allOf: [schema], nullable: true } : { ...schema, nullable: true });

const members = (list) => {
  const properties = {};
  const required = [];
  let additional;
  for (const m of list) {
    if (ts.isPropertySignature(m) && m.type) {
      const key = m.name.getText().replace(/^['"]|['"]$/g, '');
      properties[key] = convert(m.type);
      if (!m.questionToken) required.push(key);
    } else if (ts.isIndexSignatureDeclaration(m) && m.type) {
      additional = convert(m.type);
    }
  }
  const out = { type: 'object' };
  if (required.length) out.required = required;
  if (Object.keys(properties).length) out.properties = properties;
  if (additional) out.additionalProperties = additional;
  return out;
};

function convert(node) {
  switch (node.kind) {
    case ts.SyntaxKind.StringKeyword: return { type: 'string' };
    case ts.SyntaxKind.NumberKeyword: return { type: 'number' };
    case ts.SyntaxKind.BooleanKeyword: return { type: 'boolean' };
    case ts.SyntaxKind.AnyKeyword:
    case ts.SyntaxKind.UnknownKeyword: return {};
  }
  if (ts.isParenthesizedTypeNode(node)) return convert(node.type);
  if (ts.isArrayTypeNode(node)) return { type: 'array', items: convert(node.elementType) };
  if (ts.isTypeLiteralNode(node)) return members(node.members);
  const lit = literal(node);
  if (lit && lit.type !== 'null') return { type: lit.type, enum: [lit.value] };
  if (ts.isUnionTypeNode(node)) {
    const parts = node.types.filter((t) => literal(t)?.type !== 'null');
    const hasNull = parts.length !== node.types.length;
    let schema;
    const lits = parts.map(literal);
    if (lits.every((l) => l && l.type === lits[0].type)) {
      schema = { type: lits[0].type, enum: lits.map((l) => l.value) };
    } else if (parts.length === 1) {
      schema = convert(parts[0]);
    } else {
      schema = { oneOf: parts.map(convert) };
    }
    return hasNull ? nullable(schema) : schema;
  }
  if (ts.isTypeReferenceNode(node)) {
    const name = node.typeName.getText();
    const targs = node.typeArguments ?? [];
    if (name === 'Array' && targs[0]) return { type: 'array', items: convert(targs[0]) };
    if (name === 'Record' && targs[1]) return { type: 'object', additionalProperties: convert(targs[1]) };
    if (name === 'Partial' && targs[0]) {
      const inner = ts.isTypeReferenceNode(targs[0]) ? decls.find((d) => d[1] === targs[0].typeName.getText())?.[3] : null;
      const { required, ...rest } = inner && ts.isInterfaceDeclaration(inner) ? members(inner.members) : convert(targs[0]);
      return rest;
    }
    if (name === 'NonNullable' && targs[0]) {
      const { nullable: _n, ...rest } = convert(targs[0]);
      return rest.allOf && rest.allOf.length === 1 && Object.keys(rest).length === 1 ? rest.allOf[0] : rest;
    }
    if (target(name)) return ref(name);
    unknown.add(name);
    return {};
  }
  if (ts.isIntersectionTypeNode(node)) return { allOf: node.types.map(convert) };
  if (ts.isImportTypeNode(node) && node.qualifier && target(node.qualifier.getText())) return ref(node.qualifier.getText());
  if (ts.isIndexedAccessTypeNode(node) && ts.isTypeReferenceNode(node.objectType) && ts.isLiteralTypeNode(node.indexType) && ts.isStringLiteral(node.indexType.literal)) {
    const owner = decls.find((d) => d[1] === node.objectType.typeName.getText())?.[3];
    const list = owner ? (ts.isInterfaceDeclaration(owner) ? owner.members : ts.isTypeLiteralNode(owner.type) ? owner.type.members : []) : [];
    const prop = list.find((m) => ts.isPropertySignature(m) && m.name.getText().replace(/^['"]|['"]$/g, '') === node.indexType.literal.text);
    if (prop?.type) return convert(prop.type);
  }
  unknown.add(node.getText());
  return {};
}

const schemas = {};
for (const [file, name, schemaName, node] of decls) {
  current = file;
  let schema;
  if (ts.isInterfaceDeclaration(node)) {
    schema = members(node.members);
    const bases = (node.heritageClauses ?? []).flatMap((h) => h.types.map((t) => {
      const base = t.expression.getText();
      if (target(base)) return ref(base);
      unknown.add(base);
      return {};
    }));
    if (bases.length) schema = { allOf: [...bases, schema] };
  } else {
    schema = convert(node.type);
  }
  schemas[schemaName] = schema;
}

const yamlKey = (k) => (/^[A-Za-z_$][\w$-]*$/.test(k) ? k : JSON.stringify(k));
const scalar = (v) => (typeof v === 'string' ? (/^[\w-]+$/.test(v) && !['true', 'false', 'null', 'yes', 'no', 'on', 'off'].includes(v) && !/^\d/.test(v) ? v : JSON.stringify(v)) : String(v));

function dump(value, indent) {
  const pad = ' '.repeat(indent);
  let out = '';
  for (const [k, v] of Object.entries(value)) {
    if (Array.isArray(v)) {
      if (v.every((x) => typeof x !== 'object')) out += `${pad}${yamlKey(k)}: [${v.map(scalar).join(', ')}]\n`;
      else for (const [i, x] of v.entries()) out += (i === 0 ? `${pad}${yamlKey(k)}:\n` : '') + `${pad}  -\n${dump(x, indent + 4)}`;
    } else if (v && typeof v === 'object') {
      out += Object.keys(v).length ? `${pad}${yamlKey(k)}:\n${dump(v, indent + 2)}` : `${pad}${yamlKey(k)}: {}\n`;
    } else {
      out += `${pad}${yamlKey(k)}: ${k === '$ref' ? `'${v}'` : scalar(v)}\n`;
    }
  }
  return out;
}

process.stdout.write(dump(schemas, 4));
if (unknown.size) console.error(`Tipos sin resolver (quedan como {}): ${[...unknown].join(', ')}`);
